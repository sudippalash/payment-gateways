<?php

namespace Sudip\PaymentGateway\Contracts;

/**
 * The calls every gateway driver implements.
 *
 * To add a gateway, write a class that extends Sudip\PaymentGateway\Drivers\Driver
 * (it has defaults and helpers) and add it as "driver" to config/payment-gateway.php.
 *
 * A method may throw when the gateway can't be reached or data is missing:
 * PaymentManager turns the exception into a failed (or pending) result.
 * PaymentManager also fills in the result keys a driver leaves out.
 *
 * $credentials: the values of the gateway's "credentials" keys in config/payment-gateway.php.
 *
 * $payment: what the app knows about the payment.
 * - transaction_id: the app's unique id for the payment, sent to the gateway.
 * - amount: the amount to pay.
 * - currency: BDT when left out.
 * - created_at: when the payment was made. Optional, today when left out.
 * - pg_transaction_id: the gateway's id for the payment, once pay() or callback() returned one.
 * - callback_url: where the gateway sends the customer back (pay() only).
 * - ipn_url: where the gateway notifies the server. Optional (pay() only).
 * - name, email, phone, description: optional (pay() only).
 */
interface PaymentInterface
{
    /**
     * Start a payment. On success, exactly one of url, html or qr is set.
     *
     * @return array{success: bool, message: ?string, url?: ?string, html?: ?string, qr?: ?string, pg_transaction_id?: ?string, response: ?array}
     */
    public function pay(array $credentials, array $payment): array;

    /**
     * The gateway sent the customer back to callback_url with $data.
     *
     * transaction_id and amount are the values the gateway reported. PaymentManager
     * compares transaction_id with the one in $payment.
     *
     * @return array{status: 'paid'|'pending'|'failed'|'cancelled', message: ?string, transaction_id?: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array}
     */
    public function callback(array $credentials, array $payment, array $data): array;

    /**
     * The gateway notified the server at ipn_url with $data. Returns the same keys as callback().
     */
    public function ipn(array $credentials, array $payment, array $data): array;

    /**
     * Ask the gateway for the status of a payment, e.g. when its callback never arrived.
     * Returns the same keys as callback().
     */
    public function verify(array $credentials, array $payment): array;

    /**
     * Refund a payment, fully or partly.
     *
     * $refundData:
     * - transaction_id, pg_transaction_id, created_at, currency: of the payment, as in $payment.
     * - refund_id: the app's unique id for the refund.
     * - refund_amount: the amount to refund.
     * - refund_reason: why the payment is refunded. Optional.
     *
     * pg_transaction_id in the result is the gateway's id for the refund.
     *
     * @param  array{transaction_id: string, pg_transaction_id?: string, currency?: string, created_at?: mixed, refund_id?: string, refund_amount: float|string, refund_reason?: string}  $refundData
     * @return array{status: 'refunded'|'pending'|'failed', message: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array}
     */
    public function refund(array $credentials, array $refundData): array;

    /**
     * Ask the gateway for the status of a refund made with refund(). Returns the same keys as refund().
     *
     * $refundData:
     * - pg_transaction_id: the gateway's id for the payment.
     * - refund_id: the refund_id given to refund().
     * - refund_pg_transaction_id: the pg_transaction_id that refund() returned.
     * - refund_created_at: when the refund was made. Optional, today when left out.
     *
     * @param  array{pg_transaction_id?: string, refund_id?: string, refund_pg_transaction_id?: string, refund_created_at?: mixed}  $refundData
     * @return array{status: 'refunded'|'pending'|'failed', message: ?string, pg_transaction_id?: ?string, amount?: mixed, response: ?array}
     */
    public function verifyRefund(array $credentials, array $refundData): array;
}
