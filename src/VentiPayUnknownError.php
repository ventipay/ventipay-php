<?php

declare(strict_types=1);

namespace VentiPay;

/** Something failed on Venti's side (5xx), or the answer was not one the library knows. */
class VentiPayUnknownError extends VentiPayError {}
