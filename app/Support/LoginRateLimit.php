<?php
declare(strict_types=1);

/** Shared, persistent rate limit; reserve attempts before password verification. */
final class LoginRateLimit
{
    private const WINDOW = 300;
    private const IP_LIMIT = 40;
    private const PAIR_LIMIT = 5;

    public function __construct(private PDO $db) {}

    private static function keys(string $address, string $username): array
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;
        if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        $ip = $packed === false ? 'unknown' : bin2hex($packed);
        return [hash('sha256', 'ip:' . $ip), hash('sha256', 'pair:' . $ip . ':' . strtolower($username))];
    }

    /** Returns seconds until retry, or zero if the attempt was reserved. */
    public function reserve(string $address, string $username, int $now): int
    {
        [$ip, $pair] = self::keys($address, $username);
        // BEGIN IMMEDIATE serializes concurrent login requests before counting.
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $cleanup = $this->db->prepare('DELETE FROM login_attempt WHERE attempted_at <= ?');
            $cleanup->execute([$now - self::WINDOW]);
            $query = $this->db->prepare('SELECT COUNT(*) AS n, MIN(attempted_at) AS oldest FROM login_attempt WHERE bucket = ?');
            $retry = 0;
            foreach ([$ip => self::IP_LIMIT, $pair => self::PAIR_LIMIT] as $key => $limit) {
                $query->execute([$key]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                $query->closeCursor();
                if ((int) $row['n'] >= $limit) $retry = max($retry, (int) $row['oldest'] + self::WINDOW - $now);
            }
            if ($retry === 0) {
                $insert = $this->db->prepare('INSERT INTO login_attempt(bucket, attempted_at) VALUES (?, ?)');
                foreach ([$ip, $pair] as $key) $insert->execute([$key, $now]);
            }
            $this->db->exec('COMMIT');
            return $retry;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function success(string $address, string $username): void
    {
        [, $pair] = self::keys($address, $username);
        // Keep the IP-wide limit even when an account successfully logs in.
        $stmt = $this->db->prepare('DELETE FROM login_attempt WHERE bucket = ?');
        $stmt->execute([$pair]);
    }
}
