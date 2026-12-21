<?php

namespace Sudip\PaymentGateway\Drivers\Brac;

use Illuminate\Support\Arr;
use InvalidArgumentException;
use RuntimeException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * BRAC Bank cards through CyberSource. The customer pays on Secure Acceptance
 * (a signed form, signed answer); checking later and refunding go through the
 * REST API. pg_transaction_id is CyberSource's transaction id, which callback() and ipn() answer.
 */
class Brac extends Driver
{
    use BracTrait;

    protected string $gateway = 'brac';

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
            'amount' => $this->amount($payment['amount']),
            'currency' => $payment['currency'],
            'transaction_type' => 'sale',
            'override_custom_receipt_page' => $payment['callback_url'],
            'override_custom_cancel_page' => $payment['callback_url'],
            // CyberSource insists on a billing address; these are its own placeholders.
            'bill_to_email' => $payment['email'] ?? 'null@cybersource.com',
            'bill_to_forename' => 'NOREAL',
            'bill_to_surname' => 'NAME',
            'bill_to_address_line1' => '1295 Charleston Road',
            'bill_to_address_city' => 'Mountain View',
            'bill_to_address_state' => 'CA',
            'bill_to_address_postal_code' => '94043',
            'bill_to_address_country' => 'US',
        ];

        // Without it CyberSource notifies the address set in the profile, if any.
        if (filled($payment['ipn_url'] ?? null)) {
            $fields['override_backoffice_post_url'] = $payment['ipn_url'];
        }

        $signed = [...array_diff(array_keys($fields), self::UNSIGNED), 'signed_field_names', 'unsigned_field_names'];
        $fields['signed_field_names'] = implode(',', $signed);
        $fields['unsigned_field_names'] = implode(',', self::UNSIGNED);
        $fields['signature'] = $this->sign($fields, $credentials['secret_key']);

        return ['success' => true, 'message' => null, 'html' => $this->form($this->url('/pay'), $fields), 'response' => null];
    }

    /**
     * The callback and the IPN are signed by CyberSource, so nothing is asked.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        if (! isset($data['signature'], $data['signed_field_names'])
            || ! hash_equals($this->sign($data, $credentials['secret_key']), (string) $data['signature'])) {
            throw new RuntimeException('The BRAC Bank callback has a wrong signature.');
        }

        // Only the signed fields are read: the form of pay() is signed with the same key,
        // so it could be sent back as a "callback" with an unsigned decision added.
        $signed = Arr::only($data, explode(',', $data['signed_field_names']));
        $decision = $signed['decision'] ?? null;

        $paid = $decision === 'ACCEPT' && ($signed['reason_code'] ?? null) == '100' && ($signed['auth_response'] ?? null) == '00';

        return [
            'status' => $paid ? 'paid' : ($decision === 'CANCEL' ? 'cancelled' : 'failed'),
            'message' => $signed['message'] ?? null,
            'transaction_id' => $signed['req_transaction_uuid'] ?? null,
            'pg_transaction_id' => $signed['transaction_id'] ?? null,
            'amount' => $signed['auth_amount'] ?? null,
            'response' => $data,
        ];
    }

    public function verify(array $credentials, array $payment): array
    {
        // shortcut: asked by CyberSource's id, so a payment whose callback never arrived can't be checked; use its transaction search (POST /tss/v2/searches) when that is needed.
        $id = $payment['pg_transaction_id'] ?? throw new InvalidArgumentException('BRAC Bank needs the pg_transaction_id that callback() answered.');
        $data = $this->api($credentials, 'get', "/tss/v2/transactions/{$id}");

        // An approved sale has reason code 100 and is PENDING until it is settled, then TRANSMITTED.
        $paid = ($data['applicationInformation']['reasonCode'] ?? null) == 100
            && in_array($data['applicationInformation']['status'] ?? null, ['PENDING', 'TRANSMITTED'], true);

        return [
            'status' => $paid ? 'paid' : 'failed',
            'message' => null,
            'transaction_id' => $data['clientReferenceInformation']['code'] ?? null,
            'pg_transaction_id' => $id,
            'amount' => $data['orderInformation']['amountDetails']['totalAmount'] ?? null,
            'response' => $data,
        ];
    }

    public function refund(array $credentials, array $refundData): array
    {
        $id = $refundData['pg_transaction_id'];
        $transaction = $this->api($credentials, 'get', "/tss/v2/transactions/{$id}");
        $status = $transaction['applicationInformation']['status'] ?? null;
        $reference = ['clientReferenceInformation' => ['code' => $id]];

        if ($status === 'PENDING') {
            // Not settled yet, so there is nothing to refund: the sale is voided, which is all or nothing.
            $paid = $transaction['orderInformation']['amountDetails']['totalAmount'] ?? null;

            if ($paid === null || abs((float) $refundData['refund_amount'] - (float) $paid) >= 0.01) {
                return ['status' => 'failed', 'message' => 'The payment is not settled yet; until then only the full amount can be given back.', 'response' => $transaction];
            }

            $data = $this->api($credentials, 'post', "/pts/v2/payments/{$id}/voids", $reference);
        } else {
            $data = $this->api($credentials, 'post', "/pts/v2/payments/{$id}/refunds", $reference + [
                'orderInformation' => ['amountDetails' => ['totalAmount' => $this->amount($refundData['refund_amount']), 'currency' => $refundData['currency']]],
            ]);
        }

        // CyberSource answers an accepted refund with PENDING: it goes out with the next settlement.
        $done = in_array($data['status'] ?? null, ['VOIDED', 'REFUNDED', 'PENDING'], true);

        return [
            'status' => $done ? 'refunded' : 'failed',
            'message' => $data['errorInformation']['message'] ?? null,
            'pg_transaction_id' => $data['id'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $data,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        // The refund (or void) is a transaction of its own; CyberSource can take a few minutes to know it (a 404: pending).
        $id = $refundData['refund_pg_transaction_id']
            ?? throw new InvalidArgumentException('BRAC Bank needs the refund_pg_transaction_id that refund() answered.');
        $data = $this->api($credentials, 'get', "/tss/v2/transactions/{$id}");

        // Accepted, like refund() takes it: the money goes out with the next settlement.
        $done = ($data['applicationInformation']['reasonCode'] ?? null) == 100;

        return [
            'status' => $done ? 'refunded' : 'failed',
            'message' => null,
            'pg_transaction_id' => $id,
            'amount' => $data['orderInformation']['amountDetails']['totalAmount'] ?? null,
            'response' => $data,
        ];
    }
}
