<?php

namespace Sudip\PaymentGateway\Contracts;

/**
 * One gateway's payment API. To add a gateway, write a class like this (the
 * Driver base class has helpers and defaults) and add its entry, with the
 * class as "driver", to config/payment-gateway.php.
 *
 * Every method may throw when the gateway can't be reached or the data is
 * incomplete; that counts as not done.
 *
 * The request is the same for every gateway and every method:
 *
 * $credentials: the gateway's fields in config/payment-gateway.php.
 * $payment: what the app knows about the payment:
 * - transaction_id: the app's unique id for the payment, which the gateway is given (the "tran id").
 * - amount, currency (BDT when left out).
 * - created_at: when the payment was made, optional (today when left out).
 * - pg_transaction_id: the id pay() or callback() answered, once there is one.
 * - callback_url: where the gateway sends the customer back (pay).
 * - ipn_url: where the gateway notifies the server, optional (pay).
 * - name, email, phone, description: optional (pay).
 *
 * The manager fills in the keys a driver leaves out, so every gateway
 * answers the same way.
 */
interface PaymentInterface
{
    /**
     * Start a payment.
     *
     * @return array{success: bool, message: ?string, url?: ?string, html?: ?string, qr?: ?string, pg_transaction_id?: ?string, response: ?array} One of url, html or qr.
     */
    public function pay(array $credentials, array $payment): array;

    /**
     * The gateway sent the customer back to callback_url with $data.
     *
     * @return array{status: 'paid'|'pending'|'failed'|'cancelled', message: ?string, transaction_id?: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array} transaction_id and amount are what the gateway answered for; the manager compares the transaction_id with $payment's.
     */
    public function callback(array $credentials, array $payment, array $data): array;

    /**
     * The gateway notified the server at ipn_url with $data. Answers like callback().
     */
    public function ipn(array $credentials, array $payment, array $data): array;

    /**
     * Ask the gateway for the status of a payment, e.g. one whose callback never arrived. Answers like callback().
     */
    public function verify(array $credentials, array $payment): array;

    /**
     * Give money back.
     *
     * $refundData holds the $payment keys and the refund's own: refund_id,
     * refund_amount (what to give back) and refund_reason.
     *
     * @param  array{transaction_id: string, pg_transaction_id?: string, currency?: string, created_at?: mixed, refund_id?: string, refund_amount: float|string, refund_reason?: string}  $refundData
     * @return array{status: 'refunded'|'pending'|'failed', message: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array} pg_transaction_id is the gateway's id for the refund.
     */
    public function refund(array $credentials, array $refundData): array;

    /**
     * Ask the gateway for the status of a refund that refund() made.
     *
     * $refundData: pg_transaction_id (the payment's), refund_id, refund_pg_transaction_id
     * (the pg_transaction_id refund() answered) and refund_created_at (when the refund was made).
     *
     * @param  array{pg_transaction_id?: string, refund_id?: string, refund_pg_transaction_id?: string, refund_created_at?: mixed}  $refundData
     * @return array{status: 'refunded'|'pending'|'failed', message: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array} Answers like refund().
     */
    public function verifyRefund(array $credentials, array $refundData): array;
}
