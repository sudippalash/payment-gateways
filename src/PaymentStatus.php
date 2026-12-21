<?php

namespace Sudip\PaymentGateway;

/**
 * The status values the package returns, the same for every gateway.
 */
final class PaymentStatus
{
    /** The gateway confirmed the payment. */
    public const PAID = 'paid';

    /** Not finished yet, or the gateway could not be asked. Ask again later. */
    public const PENDING = 'pending';

    /** The gateway refused the payment or the refund. */
    public const FAILED = 'failed';

    /** The customer cancelled the payment. */
    public const CANCELLED = 'cancelled';

    /** The gateway accepted the refund. */
    public const REFUNDED = 'refunded';
}
