<?php

declare(strict_types=1);

namespace VentiPay;

/** No response arrived in time. */
class VentiPayTimeoutError extends VentiPayConnectionError {}
