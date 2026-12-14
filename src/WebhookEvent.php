<?php

declare(strict_types=1);

namespace VentiPay;

/**
 * What a webhook delivery carries.
 *
 * @property-read string $id
 * @property-read string $type What happened, such as `checkout.paid`.
 * @property-read bool $live False for an event of test mode.
 * @property-read array<string, mixed> $data The object the event is about, as it was when the event happened.
 */
final class WebhookEvent extends VentiObject {}
