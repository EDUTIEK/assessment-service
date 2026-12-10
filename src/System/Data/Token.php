<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\System\Data;

use DateTimeInterface;
use DateTimeImmutable;

abstract class Token implements SystemEntity
{
    /**
     * Time (seconds) until a token value should be renewed after last authentication request
     */
    public const int RENEW_INTERVAL = 60;

    abstract public function getId(): int;
    abstract public function setId(int $id): static;
    abstract public function getUserId(): int;
    abstract public function setUserId(int $user_id): static;
    abstract public function getToken(): string;
    abstract public function setToken(string $token): static;
    abstract public function getValidUntil(): ?DateTimeInterface;
    abstract public function setValidUntil(?DateTimeInterface $valid_until): static;

    public function isValid(): bool
    {
        return $this->getValidUntil() === null || $this->getValidUntil()->getTimestamp() > time();
    }

    /**
     * Refresh the validity of the token
     */
    public function refresh(?int $expire): static
    {
        if ($expire === null) {
            $this->setValidUntil(null);
        } else {
            $this->setValidUntil(new DateTimeImmutable('@' . (time() + $expire)));
        }
        return $this;
    }

    /**
     * Refresh the validity of the token and change its value
     */
    public function renew(?int $expire): static
    {
        $this->setToken(bin2hex(random_bytes(16)));
        $this->refresh($expire);
        return $this;
    }

    /**
     * Check if the token value should be renewed
     * - true, if expiration is set from now expiration or after RENEW_INTERVAL
     * - false, if expiration is removed
     */
    public function shouldRenew(?int $expire): bool
    {
        $valid = $this->getValidUntil()?->getTimestamp();

        if ($expire === null) {
            return false;
        }
        if ($valid === null) {
            return true;
        }

        return time() + $expire > $valid + self::RENEW_INTERVAL;
    }
}
