<?php
declare(strict_types=1);

namespace Signera;

/**
 * Användarkategori (FREE/PAID). Helt skild från roll (admin/uploader).
 * Kategorin styr bara om NYA ärenden kräver betalning: den ändrar aldrig befintliga ärenden,
 * eftersom documents.payment_required fryses när utkastet skapas.
 */
final class Tiers
{
    public const ALL = ['free', 'paid'];

    public static function label(string $tier): string
    {
        return $tier === 'free' ? 'Gratis' : 'Betalande';
    }

    /** Endast administratörer får ändra kategori. Kontrollen sitter här, inte bara i controllern. */
    public static function change(array $actor, int $userId, string $newTier): bool
    {
        if (($actor['role'] ?? null) !== 'admin') {
            throw new HttpError(403);
        }
        if (!in_array($newTier, self::ALL, true)) {
            throw new HttpError(400, 'Ogiltig kategori.');
        }
        return (bool) Db::transaction(function () use ($actor, $userId, $newTier) {
            $user = Db::one('SELECT id, tier FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) {
                throw new HttpError(404);
            }
            if ($user['tier'] === $newTier) {
                return false;
            }
            $now = Db::now();
            Db::run(
                'UPDATE users SET tier = ?, tier_changed_at = ?, tier_changed_by = ? WHERE id = ?',
                [$newTier, $now, $actor['id'], $userId]
            );
            Db::insert('tier_changes', [
                'user_id' => $userId,
                'old_tier' => $user['tier'],
                'new_tier' => $newTier,
                'changed_by' => $actor['id'],
                'created_at' => $now,
            ]);
            return true;
        });
    }
}
