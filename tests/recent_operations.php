<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
}

namespace HScript\Template {
    final class View {
        public static array $data = [];
        public static function setPage(string $key, array $value): void { self::$data[$key] = $value; }
        public static function showPage(): void {}
    }
}

namespace {
    use HScript\Template\View;

    // Run the actual route queries against an isolated database with two accounts.
    final class RecentOperationsDb {
        public PDO $pdo;

        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:');
            $this->pdo->exec('CREATE TABLE Users (uID INTEGER, uLogin TEXT, uMail TEXT)');
            $this->pdo->exec("INSERT INTO Users VALUES (11, 'one', 'one@example.test'), (22, 'two', 'two@example.test')");
            $this->pdo->exec('CREATE TABLE Opers (oID INTEGER, ouID INTEGER, oOper TEXT, oState INTEGER, ocID INTEGER, oSum INTEGER, oBatch TEXT)');
            $insert = $this->pdo->prepare("INSERT INTO Opers VALUES (?, ?, ?, ?, 1, 20, 'private')");
            foreach (['CASHIN', 'CASHOUT'] as $offset => $op) {
                foreach ([11, 22] as $owner) {
                    $id = $offset * 100 + $owner;
                    $insert->execute([$id, $owner, $op, 3]);
                    $insert->execute([$id + 1, $owner, $op, 1]);
                }
            }
        }

        public function select($table, $fields, $filter, $values, $order, $limit): PDOStatement {
            $where = str_replace('?d', '?', $filter);
            $query = $this->pdo->prepare("SELECT $fields FROM $table WHERE $where ORDER BY $order LIMIT $limit");
            $query->execute($values);
            return $query;
        }

        public function fetchIDRows(PDOStatement $rows, bool $unused, string $key): array {
            return array_column($rows->fetchAll(PDO::FETCH_ASSOC), null, $key);
        }
    }

    function _uid(): int { return $GLOBALS['owner']; }
    $db = new RecentOperationsDb();
    $root = dirname(__DIR__);
    $tmp = sys_get_temp_dir() . '/recent-' . bin2hex(random_bytes(8));
    mkdir($tmp . '/module', 0700, true);
    touch($tmp . '/module/auth.php');
    $path = set_include_path($tmp);
    try {
        foreach (['lastin', 'lastout'] as $offset => $route) {
            foreach ([11, 22, 33] as $owner) {
                View::$data = [];
                require "$root/module/depo/$route.php";
                $list = View::$data['list'];
                $expected = $owner === 33 ? [] : [$offset * 100 + $owner];
                if (array_values(array_intersect(array_keys($list), $expected)) !== $expected)
                    throw new RuntimeException("Missing own completed operation on $route");
                if (array_keys($list) !== $expected)
                    throw new RuntimeException("Unexpected operation on $route");
                foreach ($list as $row)
                    if (array_diff(array_keys($row), ['oID', 'ocID', 'oSum']))
                        throw new RuntimeException("Unnecessary private fields on $route");
            }
        }
    } finally {
        set_include_path($path);
        unlink($tmp . '/module/auth.php');
        rmdir($tmp . '/module');
        rmdir($tmp);
    }
    echo "Recent operations tests passed\n";
}
