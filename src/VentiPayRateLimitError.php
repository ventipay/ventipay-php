<?php

declare(strict_types=1);

namespace VentiPay;

/** Too many requests in too little time (429). */
class VentiPayRateLimitError extends VentiPayError {}
