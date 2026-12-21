<?php

namespace Sudip\PaymentGateway\Drivers\Brac;

use Illuminate\Support\Arr;
use RuntimeException;
use Sudip\PaymentGateway\Drivers\Driver;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * BRAC Bank card payments through CyberSource.
 *
 * The customer pays on CyberSource Secure Acceptance: a signed form, and a
 * signed callback. Checking a payment later and refunding use the CyberSource REST API.
 *
 * pg_transaction_id is CyberSource's transaction id, returned by callback() and ipn().
 */
class Brac extends Driver
{
    use BracTrait;

    protected string $gateway = 'brac';

    /**
     * Reason code CyberSource uses for a successful request.
     */
    private const REASON_SUCCESS = '100';

    public function pay(array $credentials, array $payment): array
    {
        $fields = [
            'access_key' => $credentials['access_key'],
            'profile_id' => $credentials['profile_id'],
            'transaction_uuid' => $payment['transaction_id'],
            'auth_trans_ref_no' => $payment['transaction_id'],
            'signed_date_time' => gmdate('Y-m-d\TH:i:s\Z'),
            'locale' => 'en',
            'reference_number' => $payment['transaction_id'],
            'amount' => $this->formatAmount($payment['amount']),
            'currency' => $payment['currency'],
            'transaction_type' => 'sale',
            'override_custom_receipt_page' => $payment['callback_url'],
            'override_custom_cancel_page' => $payment['callback_url'],
            // CyberSource requires a billing address. These are CyberSource's own placeholder values.
            'bill_to_email' => $payment['email'] ?? 'null@cybersource.com',
            'bill_to_forename' => 'NOREAL',
            'bill_to_surname' => 'NAME',
            'bill_to_address_line1' => '1295 Charleston Road',
            'bill_to_address_city' => 'Mountain View',
            'bill_to_address_state' => 'CA',
            'bill_to_address_postal_code' => '94043',
            'bill_to_address_country' => 'US',
        ];

        // Without this field CyberSource notifies the URL set in the merchant profile, if there is one.
        if (filled($payment['ipn_url'] ?? null)) {
            $fields['override_backoffice_post_url'] = $payment['ipn_url'];
        }

        // Every field is signed, except the billing fields CyberSource accepts unsigned.
        $signedFieldNames = array_diff(array_keys($fields), self::UNSIGNED_FIELDS);

        $fields['signed_field_names'] = implode(',', [...$signedFieldNames, 'signed_field_names', 'unsigned_field_names']);
        $fields['unsigned_field_names'] = implode(',', self::UNSIGNED_FIELDS);
        $fields['signature'] = $this->signFields($fields, $credentials['secret_key']);

        return [
            'success' => true,
            'message' => null,
            'html' => $this->autoSubmitForm($this->url('/pay'), $fields),
            'response' => null,
        ];
    }

    /**
     * The callback is signed by CyberSource, so it is trusted without asking CyberSource.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        if (! $this->hasValidSignature($data, $credentials['secret_key'])) {
            throw new RuntimeException('The BRAC Bank callback has a wrong signature.');
        }

        // Only signed fields are read. The form from pay() is signed with the same key, so
        // someone could post it back as a "callback" with an unsigned "decision" field added.
        $signed = Arr::only($data, explode(',', $data['signed_field_names']));
        $decision = $signed['decision'] ?? null;

        $isPaid = $decision === 'ACCEPT'
            && (string) ($signed['reason_code'] ?? '') === self::REASON_SUCCESS
            && (string) ($signed['auth_response'] ?? '') === '00';

        if ($isPaid) {
            $status = PaymentStatus::PAID;
        } elseif ($decision === 'CANCEL') {
            $status = PaymentStatus::CANCELLED;
        } else {
            $status = PaymentStatus::FAILED;
        }

        return [
            'status' => $status,
            'message' => $signed['message'] ?? null,
            'transaction_id' => $signed['req_transaction_uuid'] ?? null,
            'pg_transaction_id' => $signed['transaction_id'] ?? null,
            'amount' => $signed['auth_amount'] ?? null,
            'response' => $data,
        ];
    }

    /**
     * Note: the payment is looked up by CyberSource's id, so a payment whose callback never
     * arrived can't be checked. CyberSource's transaction search (POST /tss/v2/searches) could do that.
     */
    public function verify(array $credentials, array $payment): array
    {
        $transactionId = $this->requireValue($payment, 'pg_transaction_id', 'BRAC Bank needs the pg_transaction_id that callback() answered.');
        $transaction = $this->apiRequest($credentials, 'get', "/tss/v2/transactions/{$transactionId}");

        // An approved sale has reason code 100. Its status is PENDING until it is settled, then TRANSMITTED.
        $isPaid = $this->reasonCode($transaction) === self::REASON_SUCCESS
            && in_array($this->transactionStatus($transaction), ['PENDING', 'TRANSMITTED'], true);

        return [
            'status' => $isPaid ? PaymentStatus::PAID : PaymentStatus::FAILED,
            'message' => null,
            'transaction_id' => data_get($transaction, 'clientReferenceInformation.code'),
            'pg_transaction_id' => $transactionId,
            'amount' => $this->totalAmount($transaction),
            'response' => $transaction,
        ];
    }

    /**
     * A settled payment is refunded. A payment that isn't settled yet can only be voided,
     * and a void always cancels the full amount.
     */
    public function refund(array $credentials, array $refundData): array
    {
        $transactionId = $this->requireValue($refundData, 'pg_transaction_id', 'BRAC Bank needs the pg_transaction_id that callback() answered.');
        $transaction = $this->apiRequest($credentials, 'get', "/tss/v2/transactions/{$transactionId}");
        $reference = ['clientReferenceInformation' => ['code' => $transactionId]];

        if ($this->transactionStatus($transaction) === 'PENDING') {
            $paidAmount = $this->totalAmount($transaction);
            $isFullAmount = $paidAmount !== null && abs((float) $refundData['refund_amount'] - (float) $paidAmount) < 0.01;

            if (! $isFullAmount) {
                return [
                    'status' => PaymentStatus::FAILED,
                    'message' => 'The payment is not settled yet; until then only the full amount can be given back.',
                    'response' => $transaction,
                ];
            }

            $response = $this->apiRequest($credentials, 'post', "/pts/v2/payments/{$transactionId}/voids", $reference);
        } else {
            $response = $this->apiRequest($credentials, 'post', "/pts/v2/payments/{$transactionId}/refunds", $reference + [
                'orderInformation' => [
                    'amountDetails' => [
                        'totalAmount' => $this->formatAmount($refundData['refund_amount']),
                        'currency' => $refundData['currency'],
                    ],
                ],
            ]);
        }

        // CyberSource answers an accepted refund with PENDING: the money is sent with the next settlement.
        $isAccepted = in_array($response['status'] ?? null, ['VOIDED', 'REFUNDED', 'PENDING'], true);

        return [
            'status' => $isAccepted ? PaymentStatus::REFUNDED : PaymentStatus::FAILED,
            'message' => data_get($response, 'errorInformation.message'),
            'pg_transaction_id' => $response['id'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $response,
        ];
    }

    /**
     * The refund (or void) is a transaction of its own. CyberSource can take a few minutes
     * to know a new one; until then it answers 404, which PaymentManager turns into pending.
     */
    public function verifyRefund(array $credentials, array $refundData): array
    {
        $refundId = $this->requireValue($refundData, 'refund_pg_transaction_id', 'BRAC Bank needs the refund_pg_transaction_id that refund() answered.');
        $transaction = $this->apiRequest($credentials, 'get', "/tss/v2/transactions/{$refundId}");

        // Accepted counts as refunded, like in refund(): the money is sent with the next settlement.
        $isAccepted = $this->reasonCode($transaction) === self::REASON_SUCCESS;

        return [
            'status' => $isAccepted ? PaymentStatus::REFUNDED : PaymentStatus::FAILED,
            'message' => null,
            'pg_transaction_id' => $refundId,
            'amount' => $this->totalAmount($transaction),
            'response' => $transaction,
        ];
    }
}
