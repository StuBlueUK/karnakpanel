<?php
declare(strict_types=1);
/** DirAuthModel — protected folders (dir_auth) and their logins (dir_auth_users). */
class DirAuthModel {
    /** protected folders in scope, joined to their site
     *  @return list<array<string,mixed>> */
    public static function listFor(?int $uid): array {
        $sql = "SELECT a.id, a.domain_id, a.path, a.label, d.domain, d.ssl_enabled
                FROM dir_auth a JOIN domains d ON d.id=a.domain_id";
        if ($uid === null) return Database::query("$sql ORDER BY d.domain, a.path")->fetchAll();
        return Database::query("$sql WHERE d.user_id=? ORDER BY d.domain, a.path", [$uid])->fetchAll();
    }

    /** logins for one folder
     *  @return list<array<string,mixed>> */
    public static function usersFor(int $authId): array {
        return Database::query("SELECT id, username FROM dir_auth_users WHERE auth_id=? ORDER BY username", [$authId])->fetchAll();
    }

    /** logins for a page of folders, grouped by auth id (one query)
     *  @param list<int> $ids
     *  @return array<int,list<array<string,mixed>>> */
    public static function usersGrouped(array $ids): array {
        if (!$ids) return [];
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (Database::query("SELECT id, auth_id, username FROM dir_auth_users WHERE auth_id IN ($ph) ORDER BY username", $ids)->fetchAll() as $r) {
            $out[(int)$r['auth_id']][] = $r;
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array {
        $r = Database::query(
            "SELECT a.*, d.domain, d.user_id, d.docroot, d.ssl_enabled
             FROM dir_auth a JOIN domains d ON d.id=a.domain_id WHERE a.id=?", [$id]
        )->fetch();
        return is_array($r) ? $r : null;
    }

    public static function existsForDomain(int $domainId, string $path): bool {
        return (int)Database::query(
            "SELECT COUNT(*) c FROM dir_auth WHERE domain_id=? AND path=?", [$domainId, $path]
        )->fetch()['c'] > 0;
    }

    /** insert a folder and return its id */
    public static function create(int $domainId, string $path, string $label): int {
        Database::query("INSERT INTO dir_auth(domain_id,path,label) VALUES(?,?,?)", [$domainId, $path, $label]);
        return (int)Database::conn()->lastInsertId();
    }

    /** add a login, or reset its password when it already exists */
    public static function upsertUser(int $authId, string $username, string $hash): void {
        Database::query(
            "INSERT INTO dir_auth_users(auth_id,username,pass_hash) VALUES(?,?,?)
             ON DUPLICATE KEY UPDATE pass_hash=VALUES(pass_hash)", [$authId, $username, $hash]
        );
    }

    /** a login + the folder/site it belongs to (ownership checks)
     *  @return array<string,mixed>|null */
    public static function findUser(int $id): ?array {
        $r = Database::query(
            "SELECT u.*, a.domain_id, a.path, a.label, d.domain, d.user_id
             FROM dir_auth_users u JOIN dir_auth a ON a.id=u.auth_id
             JOIN domains d ON d.id=a.domain_id WHERE u.id=?", [$id]
        )->fetch();
        return is_array($r) ? $r : null;
    }

    /** @return array<string,mixed>|null */
    public static function findUserByName(int $authId, string $username): ?array {
        $r = Database::query("SELECT * FROM dir_auth_users WHERE auth_id=? AND username=?", [$authId, $username])->fetch();
        return is_array($r) ? $r : null;
    }

    public static function deleteUser(int $id): void {
        Database::query("DELETE FROM dir_auth_users WHERE id=?", [$id]);
    }

    public static function userCount(int $authId): int {
        return (int)Database::query("SELECT COUNT(*) c FROM dir_auth_users WHERE auth_id=?", [$authId])->fetch()['c'];
    }

    public static function delete(int $id): void {
        Database::query("DELETE FROM dir_auth WHERE id=?", [$id]);
    }
}
