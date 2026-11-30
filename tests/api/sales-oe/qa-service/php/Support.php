<?php
declare(strict_types=1);
namespace SalesOeQa;

use MiniErp\shared\AppError;
use MiniErp\shared\database\Connection;
use MiniErp\shared\database\DatabaseError;

require_once __DIR__ . '/Errors.php';

final class Clock
{
    private ?\DateTimeImmutable $instant = null;
    public function __construct(private string $date, private readonly string $timezone) {
        $this->setDate($date); new \DateTimeZone($timezone);
    }
    public function setDate(string $date): void {
        $value = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($value === false || $value->format('Y-m-d') !== $date) throw new FixtureError(400, 'INVALID_DATE', 'Invalid business date.');
        $this->date = $date; $this->instant = null;
    }
    public function setInstant(string $instant): void { $this->instant = new \DateTimeImmutable($instant); }
    public function today(): string { return $this->instant?->setTimezone(new \DateTimeZone($this->timezone))->format('Y-m-d') ?? $this->date; }
}

/** Faults are private to one fixture process; no global application clock/fault switch exists. */
final class ObservedConnection implements Connection
{
    public array $trace = [];
    public string $fault = '';
    public int $faultsTriggered = 0;
    public ?\Closure $beforeBalanceLock = null;
    public int $maxActiveDuplicates = 0;
    private array $reservationScopes = [];
    private bool $active = false;
    public function __construct(private readonly Connection $inner) {}
    private function note(string $kind, string $sql = ''): void {
        $this->trace[] = ['kind' => $kind, 'stock' => str_contains($sql, 'ME_INV_STOCK_BALANCE'),
            'reservation' => str_contains($sql, 'ME_INV_RESERVATION'), 'at' => microtime(true)];
    }
    public function arm(string $fault): void {
        if (!in_array($fault, ['', 'availability-unavailable', 'reservation-rejected', 'release-rejected', 'commit-response-lost', 'before-commit-rejected', 'oe-persistence-failed'], true)) throw new \InvalidArgumentException('Unknown fixture fault.');
        $this->fault = $fault; $this->faultsTriggered = 0;
    }
    private function trigger(): void { $this->faultsTriggered++; $this->fault = ''; }
    public function observeOrder(int $companyId, string $orderId): void {
        if ($companyId < 1 || !preg_match('/\A[1-9][0-9]{0,14}\z/D', $orderId)) throw new \InvalidArgumentException('Invalid reservation observation scope.');
        $this->reservationScopes[$companyId . ':' . $orderId] = ['company_id' => $companyId, 'order_id' => $orderId];
    }
    private function observeReservationMaximum(): void {
        foreach ($this->reservationScopes as $scope) {
            $rows = $this->inner->query("SELECT SALES_LINE_ID, COUNT(*) AS N FROM ME_INV_RESERVATION WHERE COMPANY_ID = :company_id AND SALES_ORDER_ID = :order_id AND RESERVATION_STATUS = 'ACTIVE' GROUP BY SALES_LINE_ID", $scope);
            foreach ($rows as $row) $this->maxActiveDuplicates = max($this->maxActiveDuplicates, (int) $row['N']);
        }
    }
    public function query(string $sql, array $parameters = []): array {
        $this->note('query', $sql);
        if (str_contains($sql, 'ME_INV_STOCK_BALANCE')) {
            if ($this->fault === 'availability-unavailable') { $this->trigger(); throw new DatabaseError(3113); }
            if (stripos($sql, 'FOR UPDATE') !== false && $this->beforeBalanceLock !== null) {
                $callback = $this->beforeBalanceLock; $this->beforeBalanceLock = null; $callback();
            }
        }
        return $this->inner->query($sql, $parameters);
    }
    public function execute(string $sql, array $parameters = []): int {
        $this->note('execute', $sql);
        if ($this->fault === 'release-rejected' && preg_match('/UPDATE\s+ME_INV_STOCK_BALANCE\s+SET\s+RESERVED\s*=\s*RESERVED\s*-/i', $sql)) {
            $this->trigger(); throw new DatabaseError(3113);
        }
        if ($this->fault === 'oe-persistence-failed' && preg_match('/UPDATE\s+ME_OE_DOCUMENTS\s+SET\s+STATUS/i', $sql)) {
            $this->trigger(); throw new DatabaseError(3113);
        }
        $changed = $this->inner->execute($sql, $parameters);
        if (preg_match('/(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+ME_INV_RESERVATION\b/i', $sql)) $this->observeReservationMaximum();
        if ($this->fault === 'reservation-rejected' && preg_match('/INSERT\s+INTO\s+ME_INV_RESERVATION\b/i', $sql)) {
            $this->trigger(); throw new DatabaseError(3113);
        }
        return $changed;
    }
    public function executeSchema(string $sql): void { throw new FixtureError(403, 'DDL_DISABLED', 'The fixture service never runs DDL. Apply reviewed migrations separately.'); }
    public function begin(): void { $this->inner->begin(); $this->active = true; $this->note('begin'); }
    public function commit(): void {
        if ($this->fault === 'before-commit-rejected') { $this->trigger(); throw new DatabaseError(3113); }
        $this->inner->commit(); $this->active = false; $this->note('commit');
        if ($this->fault === 'commit-response-lost') { $this->trigger(); throw new AppError('OUTCOME_UNKNOWN', 'Injected response loss after confirmed database commit.', 503); }
    }
    public function rollback(): void {
        // A lost response after a successful commit cannot be rolled back. Retain that fact.
        if ($this->active) { $this->inner->rollback(); $this->active = false; $this->note('rollback'); }
        else $this->note('rollback-impossible-after-commit');
    }
}

final class Barrier
{
    public function __construct(private readonly string $directory, private readonly string $slot, private readonly int $timeoutMs = 10000) {
        if (!in_array($slot, ['0', '1'], true)) throw new \InvalidArgumentException('Invalid barrier slot.');
    }
    public function arrive(): void {
        if (!is_dir($this->directory)) throw new FixtureError(503, 'BARRIER_MISSING', 'Parent did not create the fixture barrier.');
        file_put_contents($this->directory . '/arrived-' . $this->slot, json_encode(['at' => microtime(true)]), LOCK_EX);
        $start = hrtime(true);
        while (!is_file($this->directory . '/arrived-0') || !is_file($this->directory . '/arrived-1')) {
            if ((hrtime(true) - $start) / 1e6 > $this->timeoutMs) throw new FixtureError(504, 'BARRIER_TIMEOUT', 'Both database workers did not reach the stock-lock barrier.');
            usleep(10000);
        }
    }
}
