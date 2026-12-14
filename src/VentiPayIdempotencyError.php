<?php

declare(strict_types=1);

namespace VentiPay;

/** The idempotency key is in use by a request that has not answered (409). */
class VentiPayIdempotencyError extends VentiPayError {}
