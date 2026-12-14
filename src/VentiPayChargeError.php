<?php

declare(strict_types=1);

namespace VentiPay;

/** A charge was declined (402). `errorCode` carries the decline reason. */
class VentiPayChargeError extends VentiPayError {}
