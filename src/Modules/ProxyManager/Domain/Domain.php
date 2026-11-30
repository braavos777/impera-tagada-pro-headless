<?php

declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\Domain;

use BadMethodCallException;
use ArgumentCountError;
use LogicException;
use ImperaTagadaProHeadless\Core\ShopConnect\ConnectionString;
use ImperaTagadaProHeadless\Core\ShopConnect\SecretBox;
use ImperaTagadaProHeadless\Core\Support\StringUtil;
use ImperaTagadaProHeadless\Core\Support\Utils;

final class Domain
{
    /**
     * Fallbacks for a row or an input payload that does not carry a limit.
     *
     * They must stay in sync with the column defaults in Migration::up():
     * a domain created through the API and one created by a raw INSERT should
     * behave the same. TIME_LIMIT is in minutes — see TimeRotationStrategy.
     */
    public const DEFAULT_PAYMENT_LIMIT = 10;
    public const DEFAULT_AMOUNT_LIMIT  = 5000.00;
    public const DEFAULT_TIME_LIMIT    = 180;

    /** Key id format of the proxy's shop keys (MerchantRegistry). */
    public const KEY_ID_PATTERN = ConnectionString::KEY_ID_PATTERN;

    public const MIN_SECRET_LENGTH = ConnectionString::MIN_SECRET_LENGTH;

    /** Label of the at-rest encryption key (SecretBox): unchanged since 1.0.0, so stored secrets stay readable. */
    public const SECRET_INFO = 'impera-tagada-pro-headless/shop-key-secret-v1';

    private array $fields = [
        'id'           => null,
        'domain'       => '',
        'keyId'        => '',
        'secretEnc'    => null,
        'isActive'     => true,
        'blockedAt'    => null,
        'blockReason'  => null,
        'paymentLimit' => null,
        'paymentCount' => null,
        'amountLimit'  => null,
        'amountPaid'   => null,
        'timeLimit'    => null,
        'expiresAt'    => null,
        'lastUsedAt'   => null,
    ];

    private function __construct(array $fields)
    {
        $this->fields = array_merge($this->fields, $fields);
    }



    /**
     * Magic interception of dynamic getters and setters based on camelCase properties.
     *
     * @param string $methodName Name of the method called (e.g. 'getId', 'setName')
     * @param array $arguments Array of Passed Arguments
     * @return mixed
     * @throws BadMethodCallException
     * @throws ArgumentCountError
     */
    public function __call(string $methodName, array $arguments): mixed
    {
        /**
         * There is no branch forwarding to an existing method on purpose.
         * __call() only runs when the method is missing OR not visible to the
         * caller, so forwarding could only ever reach a non-public one — which
         * is how `$domain->__construct([...])` used to re-initialize a live
         * entity from outside the class. A public method never lands here.
         */

        // Dynamic GETTER Processing

        if (StringUtil::isGetter($methodName)) {
            $property = StringUtil::propertyCamelFromMethod($methodName);

            if ($this->has($property)) {
                return $this->fields[$property];
            }
        }

        throw new BadMethodCallException(sprintf(
            'Method "%s()" does not exist in class "%s".',
            $methodName,
            static::class
        ));
    }

    /**
     * This domain's shop key secret, issued on that proxy ("Shop keys") for
     * this shop. Never serialized out: see toPublicArray().
     */
    public function secret(): string
    {
        return SecretBox::decrypt($this->fields['secretEnc'], self::SECRET_INFO);
    }

    /**
     * A key id of the proxy's format and a secret long enough to be one.
     */
    public function hasKey(): bool
    {
        return preg_match(self::KEY_ID_PATTERN, (string) $this->fields['keyId']) === 1
            && strlen($this->secret()) >= self::MIN_SECRET_LENGTH;
    }

    /**
     * The secret is stored encrypted; an empty one keeps the stored secret.
     */
    public function changeKey(string $keyId, string $secret = ''): void
    {
        $this->fields['keyId'] = $keyId;

        if ($secret !== '') {
            $this->fields['secretEnc'] = SecretBox::encrypt($secret, self::SECRET_INFO);
        }
    }

    public function has(string $propertyName): bool
    {
        return array_key_exists($propertyName, $this->fields);
    }

    /**
     * Explicit domain action to block a domain with a valid reason.
     */
    public function block(string $reason): void
    {
        $this->fields['isActive']    = false;
        $this->fields['blockedAt']   = Utils::nowTime();
        $this->fields['blockReason'] = $reason;
    }

    public function unblock(): void
    {
        $this->fields['isActive']    = true;
        $this->fields['blockedAt']   = null;
        $this->fields['blockReason'] = null;
    }

    public function incrementPaymentCount(): void
    {
        $this->fields['paymentCount']++;
    }

    public function addPaidAmount(float $amount): void
    {
        $this->fields['amountPaid'] += $amount;
    }

    public function touch(): void
    {
        $this->fields['lastUsedAt'] = Utils::nowTime();
    }

    /**
     * Set once, by the repository, right after the INSERT that generated it.
     */
    public function assignId(int $id): void
    {
        if ($this->fields['id'] !== null) {
            throw new LogicException('Domain id is already assigned and cannot be changed.');
        }

        $this->fields['id'] = $id;
    }

    public function resetPaymentCount(): void
    {
        $this->fields['paymentCount'] = 0;
    }

    public function resetAmountPaid(): void
    {
        $this->fields['amountPaid'] = 0;
    }

    public function changeTimeLimit(int $timeLimit): void
    {
        $this->fields['timeLimit'] = $timeLimit;
    }

    public function changePaymentLimit(int $paymentLimit): void
    {
        $this->fields['paymentLimit'] = $paymentLimit;
    }

    public function changeAmountLimit(float $amountLimit): void
    {
        $this->fields['amountLimit'] = $amountLimit;
    }

    public function changeDomain(string $domain): void
    {
        $this->fields['domain'] = $domain;
    }

    // Mapping
    public static function fromDatabaseRow(array $row): self
    {

        return new self([
            'id'           => Utils::parseInteger($row['id'] ?? null),
            'domain'       => (string)($row['domain'] ?? ''),
            'keyId'        => (string)($row['key_id'] ?? ''),
            'secretEnc'    => $row['secret_enc'] ?? null,
            'isActive'     => Utils::parseBool($row['is_active'] ?? null, true),
            'blockedAt'    => Utils::parseDateTime($row['blocked_at'] ?? null),
            'blockReason'  => $row['block_reason'] ?? null,
            'paymentLimit' => Utils::parseInteger($row['payment_limit'] ?? null, self::DEFAULT_PAYMENT_LIMIT),
            'paymentCount' => Utils::parseInteger($row['payment_count'] ?? null, 0),
            'amountLimit'  => Utils::parseFloat($row['amount_limit'] ?? null, self::DEFAULT_AMOUNT_LIMIT),
            'amountPaid'   => Utils::parseFloat($row['amount_paid'] ?? null, 0.00),
            'timeLimit'    => Utils::parseInteger($row['time_limit'] ?? null, self::DEFAULT_TIME_LIMIT),
            'expiresAt'    => Utils::parseDateTime($row['expires_at'] ?? null),
            'lastUsedAt'   => Utils::parseDateTime($row['last_used_at'] ?? null),
        ]);
    }

    /**
     * Builds a brand new entity out of a (already validated and sanitized)
     * request payload.
     *
     * Separate from fromDatabaseRow() on purpose: a request carries only the
     * four editable keys, while a row carries the whole schema. Feeding request
     * params to the row mapper is what used to raise "Undefined array key"
     * warnings straight into the REST response body.
     */
    public static function fromInput(array $input): self
    {
        $domain = new self([
            'id'           => Utils::parseInteger($input['id'] ?? null),
            'domain'       => (string)($input['domain'] ?? ''),
            'paymentLimit' => Utils::parseInteger($input['payment_limit'] ?? null, self::DEFAULT_PAYMENT_LIMIT),
            'paymentCount' => 0,
            'amountLimit'  => Utils::parseFloat($input['amount_limit'] ?? null, self::DEFAULT_AMOUNT_LIMIT),
            'amountPaid'   => 0.00,
            'timeLimit'    => Utils::parseInteger($input['time_limit'] ?? null, self::DEFAULT_TIME_LIMIT),
        ]);

        $domain->changeKey((string) ($input['key_id'] ?? ''), (string) ($input['secret'] ?? ''));

        return $domain;
    }

    /**
     * For the admin screen: everything but the secret, which never leaves
     * the server once saved - only whether one is stored.
     */
    public function toPublicArray(): array
    {
        $data = $this->toDatabaseArray();

        unset($data['secret_enc']);

        $data['has_secret'] = $this->secret() !== '';

        return $data;
    }

    public function toDatabaseArray(): array
    {
        return [
            'id'            => $this->fields['id'],
            'domain'        => $this->fields['domain'],
            'key_id'        => $this->fields['keyId'],
            'secret_enc'    => $this->fields['secretEnc'],
            'is_active'     => $this->fields['isActive'] ? 1 : 0,
            'blocked_at'    => $this->fields['blockedAt']?->format('Y-m-d H:i:s'),
            'block_reason'  => $this->fields['blockReason'],
            'payment_limit' => $this->fields['paymentLimit'],
            'payment_count' => $this->fields['paymentCount'],
            'amount_limit'  => Utils::safeNumberFormat($this->fields['amountLimit']),
            'amount_paid'   => Utils::safeNumberFormat($this->fields['amountPaid']),
            'time_limit'    => $this->fields['timeLimit'],
            'expires_at'    => $this->fields['expiresAt']?->format('Y-m-d H:i:s'),
            'last_used_at'  => $this->fields['lastUsedAt']?->format('Y-m-d H:i:s'),
        ];
    }

}
