<?php

namespace BinktermPHP\Reactions;

use BinktermPHP\Database;

/**
 * Manages reaction types, per-user reactions on echomail messages and files,
 * and the reaction feature settings.
 *
 * See docs/proposals/Reactions_Proposal.md and docs/proposals/EchomailUpvote.md.
 */
class ReactionManager
{
    public const TARGET_ECHOMAIL = 'echomail';
    public const TARGET_FILE = 'file';

    /** Maximum number of new reactions a user may add per rolling minute. */
    private const RATE_LIMIT_PER_MINUTE = 60;

    private \PDO $db;

    public function __construct(?\PDO $db = null)
    {
        $this->db = $db ?? Database::getInstance()->getPdo();
    }

    /**
     * @return string[] Valid target types
     */
    public static function getTargetTypes(): array
    {
        return [self::TARGET_ECHOMAIL, self::TARGET_FILE];
    }

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    /**
     * Get the reaction settings with defaults applied.
     *
     * @return array{enabled: bool, echomail_enabled: bool, file_enabled: bool, max_age_days: int}
     */
    public function getSettings(): array
    {
        $rows = $this->db->query("SELECT key, value FROM reaction_settings")->fetchAll(\PDO::FETCH_KEY_PAIR);
        return [
            'enabled' => ($rows['enabled'] ?? '1') === '1',
            'echomail_enabled' => ($rows['echomail_enabled'] ?? '1') === '1',
            'file_enabled' => ($rows['file_enabled'] ?? '1') === '1',
            'max_age_days' => max(0, (int)($rows['max_age_days'] ?? 0)),
        ];
    }

    /**
     * Save reaction settings. Unknown keys are ignored.
     *
     * @param array<string,mixed> $settings
     */
    public function saveSettings(array $settings): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO reaction_settings (key, value) VALUES (?, ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value
        ");
        foreach (['enabled', 'echomail_enabled', 'file_enabled'] as $key) {
            if (array_key_exists($key, $settings)) {
                $stmt->execute([$key, filter_var($settings[$key], FILTER_VALIDATE_BOOLEAN) ? '1' : '0']);
            }
        }
        if (array_key_exists('max_age_days', $settings)) {
            $stmt->execute(['max_age_days', (string)max(0, (int)$settings['max_age_days'])]);
        }
    }

    /**
     * @return int[] IDs of echo areas where reactions are disabled
     */
    public function getDisabledAreaIds(): array
    {
        return array_map('intval', $this->db->query("SELECT echoarea_id FROM reaction_disabled_areas")->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Replace the set of echo areas where reactions are disabled.
     *
     * @param int[] $areaIds
     */
    public function setDisabledAreaIds(array $areaIds): void
    {
        $areaIds = array_values(array_unique(array_filter(array_map('intval', $areaIds))));
        $this->db->beginTransaction();
        try {
            $this->db->exec("DELETE FROM reaction_disabled_areas");
            $stmt = $this->db->prepare("
                INSERT INTO reaction_disabled_areas (echoarea_id)
                SELECT id FROM echoareas WHERE id = ?
                ON CONFLICT DO NOTHING
            ");
            foreach ($areaIds as $id) {
                $stmt->execute([$id]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Whether reactions are enabled globally and for a target type.
     */
    public function isEnabledFor(string $targetType, ?array $settings = null): bool
    {
        $settings ??= $this->getSettings();
        if (!$settings['enabled']) {
            return false;
        }
        return $targetType === self::TARGET_FILE ? $settings['file_enabled'] : $settings['echomail_enabled'];
    }

    // ---------------------------------------------------------------------
    // Reaction types
    // ---------------------------------------------------------------------

    /**
     * List reaction types with their allowed targets and usage counts.
     *
     * @param bool        $activeOnly Only return active types
     * @param string|null $targetType Only return types valid for this target
     * @return array<int,array<string,mixed>>
     */
    public function getTypes(bool $activeOnly = false, ?string $targetType = null): array
    {
        $rows = $this->db->query("
            SELECT rt.id, rt.key, rt.label, rt.icon, rt.sort_order, rt.is_active, rt.allow_self_react,
                   (SELECT COUNT(*) FROM reactions r WHERE r.reaction_type_id = rt.id) AS usage_count
            FROM reaction_types rt
            ORDER BY rt.sort_order, rt.id
        ")->fetchAll(\PDO::FETCH_ASSOC);

        $targets = [];
        foreach ($this->db->query("SELECT reaction_type_id, target_type FROM reaction_type_targets")->fetchAll(\PDO::FETCH_ASSOC) as $t) {
            $targets[(int)$t['reaction_type_id']][] = $t['target_type'];
        }

        $types = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $type = [
                'id' => $id,
                'key' => $row['key'],
                'label' => $row['label'],
                'icon' => $row['icon'],
                'sort_order' => (int)$row['sort_order'],
                'is_active' => (bool)$row['is_active'],
                'allow_self_react' => (bool)$row['allow_self_react'],
                'targets' => $targets[$id] ?? [],
                'usage_count' => (int)$row['usage_count'],
            ];
            if ($activeOnly && !$type['is_active']) {
                continue;
            }
            if ($targetType !== null && !in_array($targetType, $type['targets'], true)) {
                continue;
            }
            $types[] = $type;
        }
        return $types;
    }

    /**
     * Validate and normalise reaction type fields.
     *
     * @param array<string,mixed> $data
     * @param bool                $isCreate Whether the key is required
     * @return array<string,mixed>
     * @throws ReactionException
     */
    private function validateTypeData(array $data, bool $isCreate): array
    {
        $out = [];
        if ($isCreate) {
            $key = strtolower(trim((string)($data['key'] ?? '')));
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key)) {
                throw new ReactionException('errors.reactions.invalid_key', 'Invalid reaction key', 400);
            }
            $out['key'] = $key;
        }
        $label = trim((string)($data['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 64) {
            throw new ReactionException('errors.reactions.invalid_label', 'Invalid reaction label', 400);
        }
        $out['label'] = $label;
        $icon = trim((string)($data['icon'] ?? 'fa-thumbs-up'));
        if (!preg_match('/^fa-[a-z0-9-]{1,60}$/', $icon)) {
            throw new ReactionException('errors.reactions.invalid_icon', 'Invalid reaction icon', 400);
        }
        $out['icon'] = $icon;
        $out['sort_order'] = (int)($data['sort_order'] ?? 0);
        $out['is_active'] = filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $out['allow_self_react'] = filter_var($data['allow_self_react'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $targets = array_values(array_intersect(self::getTargetTypes(), (array)($data['targets'] ?? [])));
        $out['targets'] = $targets;
        return $out;
    }

    /**
     * @param int      $typeId
     * @param string[] $targets
     */
    private function saveTypeTargets(int $typeId, array $targets): void
    {
        $this->db->prepare("DELETE FROM reaction_type_targets WHERE reaction_type_id = ?")->execute([$typeId]);
        $stmt = $this->db->prepare("INSERT INTO reaction_type_targets (reaction_type_id, target_type) VALUES (?, ?)");
        foreach ($targets as $target) {
            $stmt->execute([$typeId, $target]);
        }
    }

    /**
     * Create a reaction type.
     *
     * @param array<string,mixed> $data key, label, icon, sort_order, is_active, allow_self_react, targets
     * @return int New type ID
     * @throws ReactionException
     */
    public function createType(array $data): int
    {
        $clean = $this->validateTypeData($data, true);
        $exists = $this->db->prepare("SELECT 1 FROM reaction_types WHERE key = ?");
        $exists->execute([$clean['key']]);
        if ($exists->fetchColumn()) {
            throw new ReactionException('errors.reactions.key_exists', 'A reaction type with this key already exists', 409);
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                INSERT INTO reaction_types (key, label, icon, sort_order, is_active, allow_self_react)
                VALUES (?, ?, ?, ?, ?, ?)
                RETURNING id
            ");
            $stmt->execute([
                $clean['key'], $clean['label'], $clean['icon'], $clean['sort_order'],
                $clean['is_active'] ? 'true' : 'false',
                $clean['allow_self_react'] ? 'true' : 'false',
            ]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $id = $row ? (int)$row['id'] : 0;
            $this->saveTypeTargets($id, $clean['targets']);
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Update a reaction type. The key is immutable.
     *
     * @param int                 $id
     * @param array<string,mixed> $data
     * @throws ReactionException
     */
    public function updateType(int $id, array $data): void
    {
        $clean = $this->validateTypeData($data, false);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                UPDATE reaction_types
                SET label = ?, icon = ?, sort_order = ?, is_active = ?, allow_self_react = ?,
                    updated_at = NOW() AT TIME ZONE 'UTC'
                WHERE id = ?
            ");
            $stmt->execute([
                $clean['label'], $clean['icon'], $clean['sort_order'],
                $clean['is_active'] ? 'true' : 'false',
                $clean['allow_self_react'] ? 'true' : 'false',
                $id,
            ]);
            if ($stmt->rowCount() === 0) {
                throw new ReactionException('errors.reactions.type_not_found', 'Reaction type not found', 404);
            }
            $this->saveTypeTargets($id, $clean['targets']);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Delete a reaction type and all reactions of that type.
     *
     * @throws ReactionException
     */
    public function deleteType(int $id): void
    {
        $stmt = $this->db->prepare("DELETE FROM reaction_types WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            throw new ReactionException('errors.reactions.type_not_found', 'Reaction type not found', 404);
        }
    }

    // ---------------------------------------------------------------------
    // Summaries
    // ---------------------------------------------------------------------

    /**
     * Build reaction summaries for a set of targets.
     *
     * Returns an empty list per target when reactions are disabled or no type is
     * active for the target type.
     *
     * @param string   $targetType
     * @param int[]    $ids
     * @param int|null $userId
     * @return array<int,array<int,array<string,mixed>>> target id => list of {key,label,icon,count,user_reacted}
     */
    public function getSummaries(string $targetType, array $ids, ?int $userId): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || !$this->isEnabledFor($targetType)) {
            return [];
        }
        $types = $this->getTypes(true, $targetType);
        if (!$types) {
            return [];
        }

        $typeIds = array_column($types, 'id');
        $idPh = implode(',', array_fill(0, count($ids), '?'));
        $typePh = implode(',', array_fill(0, count($typeIds), '?'));

        $stmt = $this->db->prepare("
            SELECT target_id, reaction_type_id, COUNT(*) AS cnt
            FROM reactions
            WHERE target_type = ? AND target_id IN ($idPh) AND reaction_type_id IN ($typePh)
            GROUP BY target_id, reaction_type_id
        ");
        $stmt->execute(array_merge([$targetType], $ids, $typeIds));
        $counts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $counts[(int)$row['target_id']][(int)$row['reaction_type_id']] = (int)$row['cnt'];
        }

        $mine = [];
        if ($userId) {
            $stmt = $this->db->prepare("
                SELECT target_id, reaction_type_id
                FROM reactions
                WHERE user_id = ? AND target_type = ? AND target_id IN ($idPh) AND reaction_type_id IN ($typePh)
            ");
            $stmt->execute(array_merge([$userId, $targetType], $ids, $typeIds));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $mine[(int)$row['target_id']][(int)$row['reaction_type_id']] = true;
            }
        }

        $result = [];
        foreach ($ids as $id) {
            $list = [];
            foreach ($types as $type) {
                $list[] = [
                    'key' => $type['key'],
                    'label' => $type['label'],
                    'icon' => $type['icon'],
                    'count' => $counts[$id][$type['id']] ?? 0,
                    'user_reacted' => !empty($mine[$id][$type['id']]),
                ];
            }
            $result[$id] = $list;
        }
        return $result;
    }

    /**
     * Attach a `reactions` list to each message/file row (in place).
     *
     * Echomail rows whose `echoarea_id` is in the disabled-areas list get an
     * empty list.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    public function attachToRows(array &$rows, string $targetType, ?int $userId): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            if ($targetType === self::TARGET_ECHOMAIL && ($row['type'] ?? '') === 'file') {
                continue;
            }
            $ids[] = (int)$row['id'];
        }
        $summaries = $this->getSummaries($targetType, $ids, $userId);
        $disabled = $targetType === self::TARGET_ECHOMAIL ? array_flip($this->getDisabledAreaIds()) : [];
        foreach ($rows as &$row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            if ($targetType === self::TARGET_ECHOMAIL && ($row['type'] ?? '') === 'file') {
                continue;
            }
            $areaId = $row['echoarea_id'] ?? null;
            if ($areaId !== null && isset($disabled[(int)$areaId])) {
                $row['reactions'] = [];
                continue;
            }
            $row['reactions'] = $summaries[(int)$row['id']] ?? [];
        }
        unset($row);
    }

    /**
     * Attach reactions to rows without ever breaking the caller: failures are
     * logged and the rows are returned without reaction data.
     *
     * @param array<int,array<string,mixed>> $rows
     */
    public static function attachSafely(array &$rows, string $targetType, ?int $userId): void
    {
        try {
            (new self())->attachToRows($rows, $targetType, $userId);
        } catch (\Throwable $e) {
            getServerLogger()->warning('Failed to load reactions: ' . $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Toggle
    // ---------------------------------------------------------------------

    /**
     * Resolve a target and check that the user may react to it.
     *
     * @param array<string,mixed> $user Authenticated user row
     * @return array<string,mixed> Resolved target: `created_at`, `is_own`, `echoarea_id`
     * @throws ReactionException
     */
    private function resolveTarget(string $targetType, int $targetId, array $user): array
    {
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $isAdmin = !empty($user['is_admin']);

        if ($targetType === self::TARGET_ECHOMAIL) {
            $stmt = $this->db->prepare("
                SELECT em.id, em.echoarea_id, em.from_name, em.from_address, em.date_received,
                       ea.is_active, ea.is_sysop_only
                FROM echomail em
                JOIN echoareas ea ON ea.id = em.echoarea_id
                WHERE em.id = ?
            ");
            $stmt->execute([$targetId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row || !$row['is_active'] || ($row['is_sysop_only'] && !$isAdmin)) {
                throw new ReactionException('errors.reactions.target_not_found', 'Message not found', 404);
            }
            if (in_array((int)$row['echoarea_id'], $this->getDisabledAreaIds(), true)) {
                throw new ReactionException('errors.reactions.disabled', 'Reactions are disabled', 403);
            }
            return [
                'created_at' => $row['date_received'],
                'is_own' => $this->isOwnEchomail($row, $user),
                'echoarea_id' => (int)$row['echoarea_id'],
            ];
        }

        $stmt = $this->db->prepare("SELECT id, file_area_id, owner_id, created_at FROM files WHERE id = ?");
        $stmt->execute([$targetId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            throw new ReactionException('errors.reactions.target_not_found', 'File not found', 404);
        }
        $areas = new \BinktermPHP\FileAreaManager();
        if (!$areas->canAccessFileArea((int)$row['file_area_id'], $userId, $isAdmin)) {
            throw new ReactionException('errors.reactions.target_not_found', 'File not found', 404);
        }
        return [
            'created_at' => $row['created_at'],
            'is_own' => $row['owner_id'] !== null && (int)$row['owner_id'] === $userId,
            'echoarea_id' => null,
        ];
    }

    /**
     * Whether an echomail row was written by the given user (name match and, when
     * system addresses are known, an address match).
     *
     * @param array<string,mixed> $row  echomail row with from_name, from_address
     * @param array<string,mixed> $user
     */
    private function isOwnEchomail(array $row, array $user): bool
    {
        $from = strtolower(trim((string)$row['from_name']));
        $names = array_filter([
            strtolower(trim((string)($user['username'] ?? ''))),
            strtolower(trim((string)($user['real_name'] ?? ''))),
        ]);
        if ($from === '' || !in_array($from, $names, true)) {
            return false;
        }
        try {
            $binkp = \BinktermPHP\Binkp\Config\BinkpConfig::getInstance();
            $mine = $binkp->getMyAddresses();
            $mine[] = $binkp->getSystemAddress();
            $mine = array_filter(array_map('trim', $mine));
        } catch (\Throwable $e) {
            return true;
        }
        return !$mine || in_array(trim((string)$row['from_address']), $mine, true);
    }

    /**
     * Toggle the current user's reaction on a target.
     *
     * @param array<string,mixed> $user       Authenticated user row
     * @param string              $targetType echomail or file
     * @param int                 $targetId
     * @param string              $typeKey    Reaction type key
     * @return array{active: bool, reactions: array<int,array<string,mixed>>}
     * @throws ReactionException
     */
    public function toggle(array $user, string $targetType, int $targetId, string $typeKey): array
    {
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        if (!in_array($targetType, self::getTargetTypes(), true)) {
            throw new ReactionException('errors.reactions.invalid_target', 'Invalid target type', 400);
        }
        $settings = $this->getSettings();
        if (!$this->isEnabledFor($targetType, $settings)) {
            throw new ReactionException('errors.reactions.disabled', 'Reactions are disabled', 403);
        }

        $type = null;
        foreach ($this->getTypes(true, $targetType) as $candidate) {
            if ($candidate['key'] === $typeKey) {
                $type = $candidate;
                break;
            }
        }
        if ($type === null) {
            throw new ReactionException('errors.reactions.type_not_allowed', 'This reaction is not available here', 400);
        }

        $target = $this->resolveTarget($targetType, $targetId, $user);

        $existing = $this->db->prepare("
            SELECT id FROM reactions
            WHERE user_id = ? AND target_type = ? AND target_id = ? AND reaction_type_id = ?
        ");
        $existing->execute([$userId, $targetType, $targetId, $type['id']]);
        $existingId = $existing->fetchColumn();

        if ($existingId) {
            // Removing is always allowed, regardless of age or self-react rules.
            $this->db->prepare("DELETE FROM reactions WHERE id = ?")->execute([$existingId]);
            $active = false;
        } else {
            if ($target['is_own'] && !$type['allow_self_react']) {
                throw new ReactionException('errors.reactions.self_not_allowed', 'You cannot react to your own post', 403);
            }
            if ($settings['max_age_days'] > 0 && $target['created_at']) {
                $created = new \DateTimeImmutable((string)$target['created_at'], new \DateTimeZone('UTC'));
                $limit = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                    ->modify('-' . $settings['max_age_days'] . ' days');
                if ($created < $limit) {
                    throw new ReactionException('errors.reactions.message_too_old', 'This item is too old to react to', 403);
                }
            }
            $recent = $this->db->prepare("
                SELECT COUNT(*) FROM reactions
                WHERE user_id = ? AND created_at > (NOW() AT TIME ZONE 'UTC') - INTERVAL '1 minute'
            ");
            $recent->execute([$userId]);
            if ((int)$recent->fetchColumn() >= self::RATE_LIMIT_PER_MINUTE) {
                throw new ReactionException('errors.reactions.rate_limited', 'Too many reactions, please slow down', 429);
            }
            $this->db->prepare("
                INSERT INTO reactions (user_id, target_type, target_id, reaction_type_id)
                VALUES (?, ?, ?, ?)
                ON CONFLICT DO NOTHING
            ")->execute([$userId, $targetType, $targetId, $type['id']]);
            $active = true;
        }

        $summary = $this->getSummaries($targetType, [$targetId], $userId);
        return ['active' => $active, 'reactions' => $summary[$targetId] ?? []];
    }

    // ---------------------------------------------------------------------
    // Moderation
    // ---------------------------------------------------------------------

    /**
     * List the users who reacted to a target.
     *
     * @return array<int,array<string,mixed>> rows of username, reaction key, created_at
     */
    public function getReactors(string $targetType, int $targetId): array
    {
        $stmt = $this->db->prepare("
            SELECT u.username, rt.key AS reaction_key, r.created_at
            FROM reactions r
            JOIN users u ON u.id = r.user_id
            JOIN reaction_types rt ON rt.id = r.reaction_type_id
            WHERE r.target_type = ? AND r.target_id = ?
            ORDER BY r.created_at
        ");
        $stmt->execute([$targetType, $targetId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Remove every reaction from a target.
     *
     * @return int Number of reactions removed
     */
    public function clearReactions(string $targetType, int $targetId): int
    {
        $stmt = $this->db->prepare("DELETE FROM reactions WHERE target_type = ? AND target_id = ?");
        $stmt->execute([$targetType, $targetId]);
        return $stmt->rowCount();
    }
}
