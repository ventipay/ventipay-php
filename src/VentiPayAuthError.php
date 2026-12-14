<?php

declare(strict_types=1);

namespace VentiPay;

/** The API key is missing, wrong, expired or lacks the scope (401, 403). */
class VentiPayAuthError extends VentiPayError {}
