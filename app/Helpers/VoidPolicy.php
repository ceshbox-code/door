<?php
declare(strict_types=1);

namespace App\Helpers;

/** Кто может аннулировать работу. Чистая логика без БД. */
final class VoidPolicy
{
    public const NOT_FOUND = 'not_found';
    public const ACCEPTED = 'accepted';

    /**
     * @param bool $voidAny право work.void (директор): любая работа
     * @param bool $voidOwn право work.void_own (мастер): своя, пока не принята
     * @return string|null причина отказа; null — можно
     */
    public static function deny(bool $voidAny, bool $voidOwn, int $actorId, int $ownerId, string $reviewStatus): ?string
    {
        if ($voidAny) {
            return null;
        }
        if (!$voidOwn || $actorId !== $ownerId) {
            return self::NOT_FOUND;     // чужую работу не раскрываем
        }
        return in_array($reviewStatus, ['pending', 'rejected'], true) ? null : self::ACCEPTED;
    }
}
