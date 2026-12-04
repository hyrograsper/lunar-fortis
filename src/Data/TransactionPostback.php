<?php

namespace Hyrograsper\LunarFortis\Data;

use Hyrograsper\LunarFortis\PaymentTypes\FortisPaymentType;

/**
 * What a Fortis transaction postback reported, normalised to the field names and
 * units the rest of the package uses (status_code, amounts in cents).
 *
 * This is only what Fortis said at delivery time. Deliveries can repeat or arrive
 * out of order, so trust the re-read transaction on the event instead.
 */
final readonly class TransactionPostback
{
    private function __construct(
        public string $type,
        public string $transactionId,
        public ?string $transactionApiId,
        public ?int $statusCode,
        public ?int $transactionAmount,
        public ?int $authAmount,
        public ?int $modifiedTs,
    ) {}

    /** @param array<string, mixed> $payload the form fields of the delivery */
    public static function fromPayload(array $payload): ?self
    {
        if (($payload['resource'] ?? null) !== 'transaction') {
            return null;
        }

        $data = self::decodeData($payload['data'] ?? null);

        if ($data === null) {
            return null;
        }

        $transactionId = $data['id'] ?? null;

        if (! is_string($transactionId)) {
            return null;
        }

        if (! preg_match(FortisPaymentType::TRANSACTION_ID_PATTERN, $transactionId)) {
            return null;
        }

        return new self(
            type: strtoupper(self::nonEmptyString($payload['type'] ?? null) ?? 'unknown'),
            transactionId: $transactionId,
            transactionApiId: self::nonEmptyString($data['transaction_api_id'] ?? null),
            statusCode: self::integer($data['status_id'] ?? $data['status_code'] ?? null),
            transactionAmount: self::dollarsToCents($data['transaction_amount'] ?? null),
            authAmount: self::dollarsToCents($data['auth_amount'] ?? null),
            modifiedTs: self::integer($data['modified_ts'] ?? null),
        );
    }

    /** @return array<string, mixed>|null */
    private static function decodeData(mixed $data): ?array
    {
        if (is_array($data)) {
            return $data;
        }

        if (! is_string($data)) {
            return null;
        }

        $decoded = json_decode($data, true);

        if (! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        if ($value === '') {
            return null;
        }

        return $value;
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        if (! preg_match('/^\d+$/', $value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Postbacks send amounts as dollar strings ("12.34"). Converted without
     * floats so no cent is lost to rounding.
     */
    public static function dollarsToCents(mixed $amount): ?int
    {
        if (is_int($amount)) {
            return $amount * 100;
        }

        if (! is_string($amount)) {
            return null;
        }

        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', trim($amount), $matches)) {
            return null;
        }

        $cents = ((int) $matches[2] * 100) + (int) str_pad($matches[3] ?? '', 2, '0');

        return $matches[1] === '-' ? -$cents : $cents;
    }
}
