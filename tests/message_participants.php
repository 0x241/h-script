<?php
declare(strict_types=1);

/**
 * Synthetic lifecycle regression tests for module/message participant authorization
 * and conversation summary isolation.
 *
 * Run on host:
 *   php tests/message_participants.php
 */

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
}

namespace HScript\Mail {
    final class Mailer
    {
        /** @var array<int, array<string, mixed>> */
        public static array $sent = array();

        public static function send(string $to, string $subject, string $message, string $from = ''): bool
        {
            self::$sent[] = array(
                'to' => $to,
                'subject' => $subject,
                'message' => $message,
                'from' => $from,
            );
            return true;
        }
    }
}

namespace HScript\Util {
    final class StringHelper
    {
        public static function exValue($a, $b)
        {
            return $b ?: $a;
        }

        public static function textPos(string $needle, string $haystack)
        {
            $pos = strpos($haystack, $needle);
            return $pos === false ? -1 : $pos;
        }

        public static function textSubStr(string $text, int $start, int $length = 0): string
        {
            return $length > 0 ? substr($text, $start, $length) : substr($text, $start);
        }

        public static function valueIf($cond, $value)
        {
            return $cond ? $value : '';
        }
    }
}

namespace HScript\Template {
    final class View
    {
        /** @var array<string, mixed> */
        public static array $page = array();

        public static function setPage(string $key, $value): void
        {
            self::$page[$key] = $value;
        }

        public static function emailContent(string $section, array $consts = array(), string $lang = '', string $scope = 'user'): array
        {
            return array(
                'subject' => $section . ': ' . ($consts['topic'] ?? ''),
                'message' => (string)($consts['message'] ?? '') . "\n---\n" . (string)($consts['remessage'] ?? ''),
            );
        }
    }
}

namespace {
    const HS2_NL = "\n";

    $_cfg = array(
        'Msg_Mode' => 2,
        'Msg_NoMail' => 0,
        'Sys_NotifyMail' => 'noreply@example.test',
    );
    $_user = array(
        'uID' => 1,
        'uLogin' => 'admin',
    );

    final class SyntheticMessageDb
    {
        /** @var array<int, array<string, mixed>> */
        public array $users = array();
        /** @var array<int, array<string, mixed>> */
        public array $msg = array();
        /** @var array<int, array<string, mixed>> */
        public array $mbox = array();
        private int $nextMsgId = 1;
        private int $nextBoxId = 1;

        public function addUser(int $id, string $login, string $mail, int $level = 1, string $lang = 'ru'): void
        {
            $this->users[$id] = array(
                'uID' => $id,
                'uLogin' => $login,
                'uMail' => $mail,
                'uState' => 1,
                'uLevel' => $level,
                'uLang' => $lang,
                'aName' => ucfirst($login),
                'aAvatar' => '',
                'aNoMail' => 0,
            );
        }

        public function select(string $table, string $fields = '*', string $where = '', $params = null, string $order = '', string $limit = '', string $group = ''): array
        {
            return array(
                'table' => trim($table),
                'fields' => trim($fields),
                'where' => trim($where),
                'params' => is_array($params) ? $params : array(),
                'order' => trim($order),
                'limit' => trim($limit),
                'group' => trim($group),
            );
        }

        public function insert(string $table, array $data): int
        {
            if ($table === 'Msg') {
                $id = $this->nextMsgId++;
                $data['mID'] = $id;
                $this->msg[$id] = $data;
                return $id;
            }
            if ($table === 'MBox') {
                $id = $this->nextBoxId++;
                $data['bID'] = $id;
                $data['bDeleted'] = $data['bDeleted'] ?? 0;
                $data['bRTS'] = $data['bRTS'] ?? 0;
                $this->mbox[$id] = $data;
                return $id;
            }
            throw new RuntimeException("Unsupported insert table: $table");
        }

        public function update(string $table, array $data, string $unused, string $where, array $params = array()): void
        {
            if ($table === 'Msg' && str_contains($where, 'mID=?d')) {
                $id = intval($params[0] ?? 0);
                if (isset($this->msg[$id])) {
                    if (str_contains($where, 'COALESCE(mGroup, 0)=0') && intval($this->msg[$id]['mGroup'] ?? 0) !== 0) {
                        return;
                    }
                    foreach ($data as $k => $v) {
                        $this->msg[$id][$k] = $v;
                    }
                }
                return;
            }
            throw new RuntimeException("Unsupported update: $table / $where");
        }

        public function delete(string $table, string $where, array $params = array()): void
        {
            $ids = array_map('intval', (array)($params[0] ?? array()));
            if ($table === 'MBox' && str_contains($where, 'bmID ?i')) {
                foreach ($this->mbox as $bID => $row) {
                    if (in_array(intval($row['bmID']), $ids, true)) {
                        unset($this->mbox[$bID]);
                    }
                }
            } elseif ($table === 'Msg' && str_contains($where, 'mID ?i')) {
                foreach ($ids as $id) {
                    unset($this->msg[$id]);
                }
            }
        }

        public function query(string $sql): void
        {
            if (str_contains($sql, 'UPDATE Msg SET mGroup=mID WHERE COALESCE(mGroup, 0)=0')) {
                foreach ($this->msg as $id => $row) {
                    if (intval($row['mGroup'] ?? 0) === 0) {
                        $this->msg[$id]['mGroup'] = $id;
                    }
                }
            }
        }

        public function fetch1Row(array $q)
        {
            $rows = $this->fetchRows($q);
            return $rows ? reset($rows) : array();
        }

        public function fetch1(array $q)
        {
            $row = $this->fetch1Row($q);
            if (!$row) {
                return null;
            }
            return reset($row);
        }

        public function fetchIDRows(array $q, bool $unused = false, string $idField = 'id'): array
        {
            $out = array();
            foreach ($this->fetchRows($q) as $row) {
                $out[$row[$idField]] = $row;
            }
            return $out;
        }

        public function fetchRows(array $q, $col = null): array
        {
            $table = $q['table'];
            $where = $q['where'];
            $params = $q['params'];
            $rows = array();

            if ($table === 'Users LEFT JOIN AddInfo ON auID=uID') {
                foreach ($this->users as $u) {
                    if ($where === 'uLogin=? and uState=1' && $u['uLogin'] === ($params[0] ?? '') && $u['uState'] === 1) {
                        $rows[] = $u;
                    } elseif ($where === 'uMail=?' && strtolower($u['uMail']) === strtolower((string)($params[0] ?? ''))) {
                        $rows[] = $u;
                    }
                }
                return $rows;
            }

            if ($table === 'MBox') {
                if ($where === 'bID=?d') {
                    $bID = intval($params[0] ?? 0);
                    if (isset($this->mbox[$bID])) {
                        $r = $this->mbox[$bID];
                        $rows[] = array('bID' => $r['bID'], 'bmID' => $r['bmID'], 'bRe' => $r['bRe']);
                    }
                } elseif ($where === 'bRe=?d') {
                    $bRe = intval($params[0] ?? 0);
                    foreach ($this->mbox as $r) {
                        if (intval($r['bRe']) === $bRe) {
                            $rows[] = array('bID' => $r['bID']);
                        }
                    }
                    usort($rows, static fn($a, $b) => intval($a['bID']) <=> intval($b['bID']));
                } elseif ($where === 'bmID=?d') {
                    $bmID = intval($params[0] ?? 0);
                    foreach ($this->mbox as $r) {
                        if (intval($r['bmID']) === $bmID) {
                            $rows[] = array('bID' => $r['bID']);
                        }
                    }
                    usort($rows, static fn($a, $b) => intval($a['bID']) <=> intval($b['bID']));
                }
                return $col === 1 ? array_column($rows, array_key_first($rows[0] ?? array('bID' => 0))) : $rows;
            }

            if ($table === 'MBox LEFT JOIN Msg ON mID=bmID') {
                if ($where === 'bID=?d') {
                    $bID = intval($params[0] ?? 0);
                    if (isset($this->mbox[$bID])) {
                        $m = $this->msg[intval($this->mbox[$bID]['bmID'])] ?? array();
                        $rows[] = array('mText' => $m['mText'] ?? '');
                    }
                }
                return $rows;
            }

            if ($table === 'MBox LEFT JOIN Msg ON Msg.mID=MBox.bmID') {
                if ($where === 'MBox.bID=?d') {
                    $bID = intval($params[0] ?? 0);
                    if (isset($this->mbox[$bID])) {
                        $b = $this->mbox[$bID];
                        $m = $this->msg[intval($b['bmID'])] ?? array();
                        $rows[] = array('buID' => $b['buID'], 'muID' => $m['muID'] ?? 0);
                    }
                } elseif ($where === 'COALESCE(Msg.mGroup, 0)=0') {
                    foreach ($this->mbox as $b) {
                        $m = $this->msg[intval($b['bmID'])] ?? array();
                        if (intval($m['mGroup'] ?? 0) === 0) {
                            $rows[] = array('bID' => $b['bID'], 'bmID' => $b['bmID'], 'bRe' => $b['bRe']);
                        }
                    }
                    usort($rows, static fn($a, $b) => intval($a['bID']) <=> intval($b['bID']));
                }
                return $rows;
            }

            if (str_starts_with($table, 'MBox LEFT JOIN Msg ON Msg.mID=MBox.bmID LEFT JOIN Users Sender')) {
                $bID = intval($params[0] ?? 0);
                if (isset($this->mbox[$bID])) {
                    $b = $this->mbox[$bID];
                    $m = $this->msg[intval($b['bmID'])] ?? array();
                    $s = $this->users[intval($m['muID'] ?? 0)] ?? array();
                    $r = $this->users[intval($b['buID'] ?? 0)] ?? array();
                    $rows[] = array_merge($b, $m, array(
                        'uID' => $s['uID'] ?? 0,
                        'uLogin' => $s['uLogin'] ?? '',
                        'uMail' => $s['uMail'] ?? '',
                        'uLevel' => $s['uLevel'] ?? 0,
                        'aName' => $s['aName'] ?? '',
                        'aAvatar' => $s['aAvatar'] ?? '',
                        'recipient_uID' => $r['uID'] ?? 0,
                        'recipient_login' => $r['uLogin'] ?? '',
                        'recipient_mail' => $r['uMail'] ?? '',
                        'recipient_level' => $r['uLevel'] ?? 0,
                    ));
                }
                return $rows;
            }

            if ($table === 'Msg ParticipantMsg LEFT JOIN MBox ParticipantBox ON ParticipantBox.bmID=ParticipantMsg.mID') {
                $uid = intval($params[0] ?? 0);
                $grouped = array();
                foreach ($this->msg as $m) {
                    $matchedBoxes = array();
                    foreach ($this->mbox as $b) {
                        if (intval($b['bmID']) === intval($m['mID'])) {
                            $matchedBoxes[] = $b;
                        }
                    }
                    if (!$matchedBoxes) {
                        $matchedBoxes[] = null;
                    }
                    foreach ($matchedBoxes as $b) {
                        $isSender = intval($m['muID'] ?? 0) === $uid;
                        $isRecipient = $b !== null && intval($b['buID'] ?? 0) === $uid && intval($b['bDeleted'] ?? 0) === 0;
                        if (!$isSender && !$isRecipient) {
                            continue;
                        }
                        $gid = intval($m['mGroup'] ?? 0);
                        if (!isset($grouped[$gid])) {
                            $grouped[$gid] = array(
                                'group_id' => $gid,
                                'last_ts' => (string)($m['mTS'] ?? ''),
                                'box_id' => $b !== null ? intval($b['bID']) : 0,
                            );
                        } else {
                            if (strcmp((string)($m['mTS'] ?? ''), $grouped[$gid]['last_ts']) > 0) {
                                $grouped[$gid]['last_ts'] = (string)($m['mTS'] ?? '');
                            }
                            if ($b !== null && intval($b['bID']) > $grouped[$gid]['box_id']) {
                                $grouped[$gid]['box_id'] = intval($b['bID']);
                            }
                        }
                    }
                }
                $rows = array_values($grouped);
                usort($rows, static function ($a, $b) {
                    $cmp = strcmp((string)$b['last_ts'], (string)$a['last_ts']);
                    return $cmp ?: (intval($b['group_id']) <=> intval($a['group_id']));
                });
                return $rows;
            }

            throw new RuntimeException("Unsupported select: $table / $where");
        }
    }

    $db = new SyntheticMessageDb();
    $syntheticClock = 1000;

    function timeToStamp(): string
    {
        global $syntheticClock;
        $syntheticClock += 10;
        return sprintf('%014d', $syntheticClock);
    }

    function opReadUser($uid)
    {
        global $db;
        return $db->users[intval($uid)] ?? false;
    }

    function validMail($mail): bool
    {
        return filter_var((string)$mail, FILTER_VALIDATE_EMAIL) !== false;
    }

    function asStr($arr, string $sep = ','): string
    {
        return implode($sep, (array)$arr);
    }

    function asArray($str, string $sep = "\n"): array
    {
        return array_values(array_filter(array_map('trim', explode($sep, (string)$str)), static fn($v) => $v !== ''));
    }

    function fullURL(string $path): string
    {
        return 'https://example.test/' . ltrim($path, '/');
    }

    function moduleToLink(string $module): string
    {
        return $module;
    }

    function opArrayPageGet(int $page, int $page_size, array $items): array
    {
        if ($page_size < 1) {
            return $items;
        }
        $offset = max(0, $page - 1) * $page_size;
        return array_slice($items, $offset, $page_size, true);
    }

    require_once dirname(__DIR__) . '/module/message/lib.php';

    $failures = array();
    $passed = 0;

    $assert = static function (bool $cond, string $label) use (&$failures, &$passed): void {
        if ($cond) {
            $passed++;
            return;
        }
        $failures[] = $label;
    };

    // Seed synthetic users.
    $db->addUser(1, 'admin', 'admin@example.test', 90, 'ru');
    $db->addUser(2, 'alice', 'alice@example.test', 1, 'ru');
    $db->addUser(3, 'bob', 'bob@example.test', 1, 'en');
    $db->addUser(4, 'eve', 'eve@example.test', 1, 'ru');
    $db->addUser(5, 'mallory', 'mallory@example.test', 1, 'en');

    // 1. Private message Alice -> Bob.
    $m1 = messageSend(2, '', 'bob', array(), 'Hello Bob', 'First secret from Alice');
    $assert(is_int($m1) && $m1 > 0, 'Alice sends initial private message to Bob');
    $assert(intval($db->msg[$m1]['mGroup']) === $m1, 'Initial message gets canonical mGroup = mID');
    $b1 = intval($db->fetch1($db->select('MBox', 'bID', 'bmID=?d', array($m1))));
    $assert($b1 > 0, 'Initial message creates MBox row for Bob');

    // 2. Authorized reply Bob -> Alice.
    $m2 = messageSend(3, '', 'alice', array('re' => $b1, 'group' => $m1), 'Re: Hello Bob', 'Reply from Bob');
    $assert(is_int($m2) && $m2 > 0, 'Bob replies to Alice inside the same thread');
    $assert(intval($db->msg[$m2]['mGroup']) === $m1, 'Reply preserves canonical root mGroup');
    $b2 = intval($db->fetch1($db->select('MBox', 'bID', 'bmID=?d', array($m2))));
    $assert(messageBoxBelongsToUser($b1, 2) && messageBoxBelongsToUser($b1, 3), 'Both Alice and Bob own box b1');
    $assert(!messageBoxBelongsToUser($b1, 4), 'Outsider Eve does not own box b1');

    // 3. Outsider Eve tries to reply into Alice/Bob thread.
    $msgCountBefore = count($db->msg);
    $boxCountBefore = count($db->mbox);
    $mailCountBefore = count(\HScript\Mail\Mailer::$sent);
    $eveRes = messageSend(4, '', 'alice', array('re' => $b1), 'Injected', 'Eve tries to attach');
    $assert($eveRes === 'message_not_found', 'Outsider reply into foreign thread is rejected');
    $assert(count($db->msg) === $msgCountBefore && count($db->mbox) === $boxCountBefore, 'Rejected outsider reply writes no rows');
    $assert(count(\HScript\Mail\Mailer::$sent) === $mailCountBefore, 'Rejected outsider reply sends no email');

    // 4. Participant Alice tries to attach outsider Eve via recipient mismatch.
    $injectRes = messageSend(2, '', 'eve', array('re' => $b2), 'Re: Hello Bob', 'Adding Eve to private thread');
    $assert($injectRes === 'to_wrong', 'Replying to non-participant recipient is rejected');
    $assert(count($db->msg) === $msgCountBefore && count($db->mbox) === $boxCountBefore, 'Rejected recipient injection writes no rows');
    $assert(count(\HScript\Mail\Mailer::$sent) === $mailCountBefore, 'Rejected recipient injection sends no email');

    // 5. Arbitrary mGroup attachment on new message and mismatched mGroup on reply.
    $spoofGroupNew = messageSend(4, '', 'mallory', array('re' => 0, 'group' => $m1), 'Spoof', 'Attach to Alice group');
    $assert($spoofGroupNew === 'message_not_found', 'New message with arbitrary mGroup is rejected');
    $spoofGroupReply = messageSend(2, '', 'bob', array('re' => $b2, 'group' => 99999), 'Spoof', 'Wrong group on reply');
    $assert($spoofGroupReply === 'message_not_found', 'Reply with mismatched mGroup is rejected');
    $assert(count($db->msg) === $msgCountBefore && count($db->mbox) === $boxCountBefore, 'Spoofed group writes no rows');

    // 6. Non-existent reply box.
    $missingRe = messageSend(2, '', 'bob', array('re' => 99999), 'Missing', 'No such box');
    $assert($missingRe === 'message_not_found', 'Reply to non-existent MBox row is rejected');

    // 7. Admin reply into customer thread succeeds with admin_reply flag.
    $mAdmin = messageSend(1, '', 'alice', array('re' => $b1, 'group' => $m1, 'admin_reply' => true), 'Re: Hello Bob', 'Admin follow-up');
    $assert(is_int($mAdmin) && $mAdmin > 0, 'Admin reply to customer thread succeeds');
    $assert(intval($db->msg[$mAdmin]['mGroup']) === $m1, 'Admin reply keeps canonical root mGroup');

    // 8. Admin broadcast (re=0, group=0) still works and isolates recipients.
    $mCast = messageSend(1, '', array('alice', 'bob', 'eve'), array(), 'Broadcast', 'System announcement');
    $assert(is_int($mCast) && $mCast > 0, 'Admin broadcast to multiple users succeeds');
    $aliceCastBox = 0;
    $eveCastBox = 0;
    foreach ($db->mbox as $row) {
        if (intval($row['bmID']) === $mCast && intval($row['buID']) === 2) {
            $aliceCastBox = intval($row['bID']);
        }
        if (intval($row['bmID']) === $mCast && intval($row['buID']) === 4) {
            $eveCastBox = intval($row['bID']);
        }
    }
    $assert($aliceCastBox > 0 && $eveCastBox > 0 && $aliceCastBox !== $eveCastBox, 'Broadcast creates separate MBox rows per recipient');
    $eveOnAliceCast = messageSend(4, '', 'alice', array('re' => $aliceCastBox), 'Re: Broadcast', 'Cross-recipient reply');
    $assert($eveOnAliceCast === 'message_not_found', 'Broadcast recipient cannot reply using another recipient box');

    // 9. Conversation summary isolation against injected foreign metadata/rows.
    $aliceBefore = messageUserConversationSummaries(2, 1, 20);
    $aliceThreadSummaryBefore = null;
    foreach ($aliceBefore as $row) {
        if (intval($row['_RootMessageID']) === $m1) {
            $aliceThreadSummaryBefore = $row;
        }
    }
    $assert($aliceThreadSummaryBefore !== null, 'Alice summary contains her conversation with Bob');
    $expectedCount = intval($aliceThreadSummaryBefore['_MessageCount']);
    $expectedTs = (string)$aliceThreadSummaryBefore['mTS'];

    // Inject unrelated Eve -> Mallory message sharing Alice/Bob mGroup and later timestamp.
    $foreignMsgId = $db->insert('Msg', array(
        'muID' => 4,
        'mTS' => '99999999999999',
        'mMail' => '',
        'mAttn' => 0,
        'mTopic' => 'Foreign Secret Topic',
        'mText' => 'Foreign secret payload',
        'mLang' => 'ru',
        'mGroup' => $m1,
        'mTo' => 'mallory',
        'mToCnt' => 1,
    ));
    $foreignBoxId = $db->insert('MBox', array(
        'buID' => 5,
        'bmID' => $foreignMsgId,
        'bRe' => $b2, // Attached directly to Alice/Bob chain in legacy/corrupt data
        'buID2' => 4,
        'bMail' => '',
        'bRTS' => 0,
    ));

    $aliceAfter = messageUserConversationSummaries(2, 1, 20);
    $aliceThreadSummaryAfter = null;
    foreach ($aliceAfter as $row) {
        if (intval($row['_RootMessageID']) === $m1) {
            $aliceThreadSummaryAfter = $row;
        }
    }
    $assert($aliceThreadSummaryAfter !== null, 'Alice summary still contains her conversation after foreign injection');
    $assert(intval($aliceThreadSummaryAfter['_MessageCount']) === $expectedCount, 'Foreign row does not inflate Alice _MessageCount');
    $assert((string)$aliceThreadSummaryAfter['mTS'] === $expectedTs, 'Foreign metadata does not bump Alice summary mTS');
    $assert(intval($aliceThreadSummaryAfter['bID']) !== $foreignBoxId, 'Alice summary does not expose foreign bID');
    $assert(($aliceThreadSummaryAfter['mText'] ?? '') !== 'Foreign secret payload', 'Alice summary does not leak foreign message text');
    $assert(!in_array($aliceThreadSummaryAfter['_Peer'] ?? '', array('eve', 'mallory'), true), 'Alice summary does not leak foreign peers');

    $eveSummaries = messageUserConversationSummaries(4, 1, 20);
    $eveSeesAlicePrivate = false;
    foreach ($eveSummaries as $row) {
        if (strpos((string)($row['mText'] ?? ''), 'Alice') !== false) {
            $eveSeesAlicePrivate = true;
        }
    }
    $assert(!$eveSeesAlicePrivate, 'Eve summary does not leak Alice private message text');

    // 10. Helper direct checks.
    $fullThread = messageThreadByBox($b1);
    $aliceVisible = messageFilterThreadForUser($fullThread, 2);
    foreach ($aliceVisible as $item) {
        $assert(intval($item['buID']) === 2 || intval($item['muID']) === 2, 'Filtered thread only contains rows belonging to Alice');
    }
    $assert(messageThreadParticipantMatches($aliceVisible, $db->users[3]), 'Bob matches Alice visible thread');
    $assert(!messageThreadParticipantMatches($aliceVisible, $db->users[4]), 'Eve does not match Alice visible thread');

    if ($failures) {
        fwrite(STDERR, "FAILED (" . count($failures) . "):\n- " . implode("\n- ", $failures) . "\n");
        exit(1);
    }

    echo "OK: {$passed} assertions passed\n";
    exit(0);
}
