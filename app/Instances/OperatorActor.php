<?php

namespace App\Instances;

use App\Audit\OperatorLog;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

/**
 * Betreiberperson eines Befehls als Handelnde im Baustein Servicekonten von eduksx/core (#91, Auflage Datenschutz 1):
 * kein Konto, keine Anmeldung. Kennung `operator:<Kürzel>` (höchstens 49 Zeichen, Spalte 64); nur dieses Objekt hat das
 * Recht `ident.operate`.
 */
final class OperatorActor implements Authenticatable
{
    public const PREFIX = 'operator:';

    public function __construct(public readonly string $operator)
    {
        if (preg_match(OperatorLog::PATTERN, $operator) !== 1) {
            throw new InvalidArgumentException('Ungültiges Kürzel der Betreiberperson.');
        }
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return self::PREFIX.$this->operator;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): string
    {
        return '';
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
