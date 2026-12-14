<?php

declare(strict_types=1);

namespace VentiPay;

/** A webhook's signature did not match its payload. */
class VentiPaySignatureVerificationError extends VentiPayError {}
