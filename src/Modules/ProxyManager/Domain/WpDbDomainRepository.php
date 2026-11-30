<?php


declare(strict_types=1);

namespace ImperaTagadaProHeadless\Modules\ProxyManager\Domain;

use ImperaTagadaProHeadless\Core\Config\PluginConfig;
use RuntimeException;
use wpdb;

final class WpDbDomainRepository
{
    private wpdb $db;

    private string $tableName;

    public function __construct(PluginConfig $config)
    {
        global $wpdb;

        $this->db = $wpdb;
        // Name of your custom domain limit table
        $this->tableName = $config->table($this->db);
    }

    public function findById(int $id): ?Domain
    {
        $row = $this->db->get_row(
            $this->db->prepare("SELECT * FROM {$this->tableName} WHERE id = %d LIMIT 1", $id),
            ARRAY_A
        );

        return $this->hydrateRow($row);
    }

    public function findByDomain(string $domainName): ?Domain
    {
        $row = $this->db->get_row(
            $this->db->prepare("SELECT * FROM {$this->tableName} WHERE domain = %s LIMIT 1", $domainName),
            ARRAY_A
        );

        return $this->hydrateRow($row);
    }

    /**
     * Any status: a push or a reconcile for an order whose domain was blocked
     * since is still signed with that domain's key.
     */
    public function findByKeyId(string $keyId): ?Domain
    {
        if (preg_match(Domain::KEY_ID_PATTERN, $keyId) !== 1) {
            return null;
        }

        $row = $this->db->get_row(
            $this->db->prepare("SELECT * FROM {$this->tableName} WHERE key_id = %s LIMIT 1", $keyId),
            ARRAY_A
        );

        return $this->hydrateRow($row);
    }

    /**
     * Whether the pool can serve a payment at all: an active domain with a key.
     */
    public function hasUsableDomain(): bool
    {
        foreach ($this->findActive() as $domain) {
            if ($domain->hasKey()) {
                return true;
            }
        }

        return false;
    }

    public function findActive(): array
    {
        $rows = $this->db->get_results(
            "SELECT * FROM {$this->tableName} WHERE is_active = 1 ORDER BY created_at DESC",
            ARRAY_A
        );

        return $this->hydrateRows($rows);
    }

    public function findAll(): array
    {
        $rows = $this->db->get_results(
            "SELECT * FROM {$this->tableName} ORDER BY COALESCE(last_used_at, created_at) DESC",
            ARRAY_A
        );

        return $this->hydrateRows($rows);
    }

    public function findLastUsed(): ?Domain
    {
        $row = $this->db->get_row(
            "SELECT * FROM {$this->tableName} WHERE is_active = 1 {$this->hasKeySql()} ORDER BY COALESCE(last_used_at, created_at) DESC LIMIT 1",
            ARRAY_A
        );

        return $this->hydrateRow($row);
    }

    public function findNextAvailable(Domain $currentDomain): ?Domain
    {

        $row = $this->db->get_row(
            $this->db->prepare("SELECT * FROM {$this->tableName} WHERE id > %d AND is_active = 1 {$this->hasKeySql()} ORDER BY id ASC LIMIT 1",
                $currentDomain->getId()),
            ARRAY_A
        );

        /**
         * Ring rotation. No prepare() here: the query carries no placeholder,
         * and passing an argument to prepare() without one makes WordPress
         * complain through _doing_it_wrong().
         */
        if (!$row) {

            $row = $this->db->get_row(
                "SELECT * FROM {$this->tableName} WHERE is_active = 1 {$this->hasKeySql()} ORDER BY id ASC LIMIT 1",
                ARRAY_A
            );
        }

        return $this->hydrateRow($row);
    }


    public function save(Domain $domain): void
    {

        $id = $domain->getId();

        $data = $domain->toDatabaseArray();

        if ($id === null) {

            // 1: New Entry (Insert). The PK is left to AUTO_INCREMENT.
            unset($data['id']);

            $inserted = $this->db->insert($this->tableName, $data);

            if ($inserted === false) {
                throw new RuntimeException("Failed to insert new domain entity into database.");
            }

            /**
             * Hand the generated id back to the entity, so saving the same
             * object twice updates it instead of inserting a duplicate.
             */
            $domain->assignId((int) $this->db->insert_id);

        } else {

            // 2: Updating an Existing Record (Update). The PK stays out of the payload.
            unset($data['id']);

            $updated = $this->db->update(
                $this->tableName,
                $data,
                ['id' => $id]
            );

            if ($updated === false) {
                throw new RuntimeException(sprintf("Failed to update domain entity with ID %d.", $id));
            }
        }
    }

    /**
     * Removes a single Domain record safely using its primary key.
     */
    public function delete(Domain $domain): void
    {
        $id = $domain->getId();

        if ($id === null) {
            return; // The entity has not yet been saved in the database, there is nothing to delete
        }

        $deleted = $this->db->delete($this->tableName, ['id' => $id], ['%d']);

        if ($deleted === false) {
            throw new RuntimeException(sprintf("Failed to delete domain entity with ID %d.", $id));
        }
    }


    /**
     * Executes safe batch deletion inside prepared query statements.
     * @param array $ids
     * @return int Number of Deleted Records
     */
    public function deleteByIds(array $ids): int
    {

        if (empty($ids)) {
            return 0;
        }

        // Clear the ID from possible injections, leading strictly to int
        $cleanIds = array_map('absint', $ids);

        // Form a line of placeholders, for example: "%d,%d,%d"
        $placeholders = implode(',', array_fill(0, count($cleanIds), '%d'));

        $query = $this->db->prepare(
            "DELETE FROM {$this->tableName} WHERE id IN ($placeholders)",
            $cleanIds
        );

        $deletedCount = $this->db->query($query);

        if ($deletedCount === false) {
            throw new RuntimeException("Database error occurred during batch domain deletion.");
        }

        return (int) $deletedCount;
    }


    /**
     * A domain without a shop key never becomes the current one: a payment
     * through it could not be signed (contract v1, 3.3).
     */
    private function hasKeySql(): string
    {
        return "AND key_id <> '' AND secret_enc IS NOT NULL AND secret_enc <> ''";
    }

    private function hydrateRow(?array $row): ?Domain
    {
        if (!$row) {
            return null;
        }

        return Domain::fromDatabaseRow($row);
    }

    private function hydrateRows(?array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        return array_map(fn(array $row) => Domain::fromDatabaseRow($row), $rows);
    }
}
