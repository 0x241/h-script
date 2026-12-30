<?php
declare(strict_types=1);

use HScript\Application;

function hsIdUniqueIndex(PDO $pdo, string $table, array $wanted): bool
{
    $keys = [];
    foreach ($pdo->query("SHOW INDEX FROM ".$table) as $index) {
        if (!(int)$index['Non_unique'] && $index['Sub_part'] === null) {
            $keys[$index['Key_name']][(int)$index['Seq_in_index']] = strtolower((string)$index['Column_name']);
        }
    }
    foreach ($keys as $key) {
        ksort($key);
        if (array_values($key) === $wanted) return true;
    }
    return false;
}

function hsIdVerifyTable(PDO $pdo): void
{
    $columns = $pdo->query('SHOW FULL COLUMNS FROM HsIdLink')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $engine = $pdo->query("SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='HsIdLink'")->fetchColumn();
    if ($engine !== 'InnoDB' ||
        ($columns['subjectHash']['Type'] ?? '') !== 'char(64)' || $columns['subjectHash']['Collation'] !== 'ascii_bin' ||
        !preg_match('~\Abigint(?:\([0-9]+\))? unsigned\z~', $columns['uid']['Type'] ?? '') ||
        ($columns['linkedAt']['Type'] ?? '') !== 'datetime' ||
        $columns['subjectHash']['Null'] !== 'NO' || $columns['uid']['Null'] !== 'NO' ||
        !hsIdUniqueIndex($pdo, 'HsIdLink', ['subjecthash']) || !hsIdUniqueIndex($pdo, 'HsIdLink', ['uid'])) {
        throw new RuntimeException();
    }
}

// Only a confirmed local administrator POST may provision this optional table.
// Do not change the versioned core schema or fill in for a missing backup.
function hsIdSchema(PDO $pdo, bool $apply): array
{
    if ($pdo->inTransaction()) throw new RuntimeException();
    $schema = $pdo->query("SELECT ssVersion FROM SchemaState WHERE ssKey='current'")->fetchColumn();
    if ($schema !== Application::schemaVersion() || !hsIdUniqueIndex($pdo, 'Cfg', ['module', 'prop'])) {
        throw new RuntimeException();
    }
    $pdo->query('SELECT uID FROM Users LIMIT 0');
    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='HsIdLink'")->fetchColumn();
    if (!$exists && $apply) {
        if ($pdo->query("SELECT 1 FROM Cfg WHERE Module='HSID' LIMIT 1")->fetchColumn()) throw new RuntimeException();
        $pdo->exec("CREATE TABLE IF NOT EXISTS HsIdLink (
            subjectHash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            uid BIGINT UNSIGNED NOT NULL UNIQUE,
            linkedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $exists = true;
    }
    if ($exists) hsIdVerifyTable($pdo);

    if ($apply) {
        $pdo->exec("INSERT INTO Cfg (Module, Prop, Val) VALUES
            ('HSID','Enabled','0'), ('HSID','Registration','0'), ('HSID','Passwordless','0')
            ON DUPLICATE KEY UPDATE Val = Val");
    }
    $config = $pdo->query("SELECT Prop,Val FROM Cfg WHERE Module='HSID' AND Prop IN ('Enabled','Registration','Passwordless')")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($config as $flag) {
        if (!in_array($flag, ['0', '1'], true)) throw new RuntimeException();
    }
    $ready = (bool)$exists && isset($config['Enabled'], $config['Registration'], $config['Passwordless']);
    if (!$ready && $apply) throw new RuntimeException();
    return [$ready, $config];
}
