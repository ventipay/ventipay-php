<?php

declare(strict_types=1);

namespace VentiPay;

/** The request is not valid: a bad parameter, or a state that does not allow it (400). */
class VentiPayInvalidError extends VentiPayError {}
