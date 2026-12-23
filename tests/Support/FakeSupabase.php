<?php

namespace Tests\Support;

use App\Services\SupabaseService;

/**
 * In-memory stand-in for SupabaseService used by the invoice tests.
 *
 * It keeps rows in plain arrays and understands the small subset of the
 * PostgREST dialect the invoice and order-sale services use: eq./in. filters,
 * limit, find by id with the embeds the services ask for, and the write
 * methods. It also records every write so a test can assert that rendering an
 * invoice changed nothing.
 */
class FakeSupabase extends SupabaseService
{
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];

    /** @var array<string, array<int, string>> table => columns the test wants reported as missing */
    public array $missingColumns = [];

    /** @var array<int, array{table: string, method: string, data: mixed}> */
    public array $writes = [];

    /** When true, the next sales insert pretends the unique index refused it. */
    public bool $refuseNextSaleInsert = false;

    /** When true, the next sale_items insertMany fails. */
    public bool $failNextSaleItemsInsert = false;

    /** When true, the next invoice_payments insert fails. */
    public bool $failNextInvoicePaymentInsert = false;

    public ?string $lastError = null;

    public int $nextId = 1000;

    /** Simulate a racing request having already inserted this linked sale. */
    public ?array $raceSale = null;

    public function __construct(array $tables = [])
    {
        $this->tables = $tables;
    }

    public function query(string $table, array $params = []): array
    {
        $rows = $this->tables[$table] ?? [];
        $rows = array_values(array_filter($rows, fn ($row) => $this->matches($row, $params)));

        $select = (string) ($params['select'] ?? '*');
        $rows = array_map(fn ($row) => $this->hydrate($table, $row, $select), $rows);

        if (isset($params['limit'])) {
            $rows = array_slice($rows, 0, max(0, (int) $params['limit']));
        }

        return $rows;
    }

    public function queryFresh(string $table, array $params = []): array
    {
        return $this->query($table, $params);
    }

    public function find(string $table, int|string $id, string $select = '*'): ?array
    {
        foreach ($this->tables[$table] ?? [] as $row) {
            if ((string) ($row['id'] ?? '') === (string) $id) {
                return $this->hydrate($table, $row, $select);
            }
        }

        return null;
    }

    public function tableHasColumn(string $table, string $column): bool
    {
        if (in_array($column, $this->missingColumns[$table] ?? [], true)) {
            return false;
        }

        foreach ($this->tables[$table] ?? [] as $row) {
            if (array_key_exists($column, $row)) {
                return true;
            }
        }

        return true;
    }

    public function insert(string $table, array|object $data): ?array
    {
        $row = (array) $data;
        $this->writes[] = ['table' => $table, 'method' => 'insert', 'data' => $row];

        if ($table === 'invoice_payments' && $this->failNextInvoicePaymentInsert) {
            $this->failNextInvoicePaymentInsert = false;
            $this->lastError = 'invoice_payments insert failed';

            return null;
        }

        if ($table === 'sales' && $this->refuseNextSaleInsert) {
            $this->refuseNextSaleInsert = false;
            $this->lastError = 'duplicate key value violates unique constraint "sales_order_id_unique"';
            if ($this->raceSale !== null) {
                $this->tables['sales'][] = $this->raceSale;
                $this->raceSale = null;
            }

            return null;
        }

        // Enforce the unique sales.order_id rule like the real index does.
        if ($table === 'sales' && !empty($row['order_id'])) {
            foreach ($this->tables['sales'] ?? [] as $existing) {
                if ((int) ($existing['order_id'] ?? 0) === (int) $row['order_id']) {
                    $this->lastError = 'duplicate key value violates unique constraint "sales_order_id_unique"';

                    return null;
                }
            }
        }

        $row['id'] = $row['id'] ?? $this->nextId++;
        $this->tables[$table][] = $row;

        return $row;
    }

    public function insertMany(string $table, array $records): ?array
    {
        if ($table === 'sale_items' && $this->failNextSaleItemsInsert) {
            $this->failNextSaleItemsInsert = false;
            $this->lastError = 'sale_items insert failed';

            return null;
        }

        $out = [];
        foreach ($records as $record) {
            $row = (array) $record;
            $row['id'] = $row['id'] ?? $this->nextId++;
            $this->tables[$table][] = $row;
            $this->writes[] = ['table' => $table, 'method' => 'insertMany', 'data' => $row];
            $out[] = $row;
        }

        return $out;
    }

    public function update(string $table, array|object $data, array $conditions): array
    {
        $data = (array) $data;
        $this->writes[] = ['table' => $table, 'method' => 'update', 'data' => $data];
        $updated = [];

        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if (!$this->matches($row, $conditions, exact: true)) {
                continue;
            }

            $row = array_merge($row, $data);
            $this->tables[$table][$i] = $row;
            $updated[] = $row;
        }

        return $updated;
    }

    public function delete(string $table, array $conditions): bool
    {
        $this->writes[] = ['table' => $table, 'method' => 'delete', 'data' => $conditions];
        $this->tables[$table] = array_values(array_filter(
            $this->tables[$table] ?? [],
            fn ($row) => !$this->matches($row, $conditions, exact: true)
        ));

        return true;
    }

    public function lastErrorMessage(): ?string
    {
        return $this->lastError;
    }

    /** Number of write calls against a table (optionally by method). */
    public function writeCount(?string $table = null, ?string $method = null): int
    {
        return count(array_filter($this->writes, function ($w) use ($table, $method) {
            return ($table === null || $w['table'] === $table)
                && ($method === null || $w['method'] === $method);
        }));
    }

    private function matches(array $row, array $conditions, bool $exact = false): bool
    {
        foreach ($conditions as $column => $value) {
            if (in_array($column, ['select', 'order', 'limit', 'offset', 'range', 'columns', 'count'], true)) {
                continue;
            }

            if (!is_string($value)) {
                if ((string) ($row[$column] ?? '') !== (string) $value) {
                    return false;
                }
                continue;
            }

            if (preg_match('/^eq\.(.*)$/', $value, $m)) {
                if ((string) ($row[$column] ?? '') !== $m[1]) {
                    return false;
                }
            } elseif (preg_match('/^in\.\((.*)\)$/', $value, $m)) {
                $allowed = array_map('trim', explode(',', $m[1]));
                if (!in_array((string) ($row[$column] ?? ''), $allowed, true)) {
                    return false;
                }
            } elseif ($exact && (string) ($row[$column] ?? '') !== $value) {
                return false;
            }
        }

        return true;
    }

    /** Attach the relations a select string asks for (customer, cashier, branch, items, product). */
    private function hydrate(string $table, array $row, string $select): array
    {
        if ($select === '*' || $select === '') {
            return $row;
        }

        if (str_contains($select, 'customer:customers') && !empty($row['customer_id'])) {
            foreach ($this->tables['customers'] ?? [] as $c) {
                if ((string) $c['id'] === (string) $row['customer_id']) {
                    $row['customer'] = $c;
                    break;
                }
            }
        }

        if (str_contains($select, 'cashier:users') && !empty($row['cashier_id'])) {
            foreach ($this->tables['users'] ?? [] as $u) {
                if ((string) $u['id'] === (string) $row['cashier_id']) {
                    $row['cashier'] = $u;
                    break;
                }
            }
        }

        if (str_contains($select, 'branch:branches') && !empty($row['branch_id'])) {
            foreach ($this->tables['branches'] ?? [] as $b) {
                if ((string) $b['id'] === (string) $row['branch_id']) {
                    $row['branch'] = $b;
                    break;
                }
            }
        }

        $itemTable = null;
        $fk = null;
        if ($table === 'sales' && str_contains($select, 'items:sale_items')) {
            $itemTable = 'sale_items';
            $fk = 'sale_id';
        } elseif ($table === 'orders' && str_contains($select, 'items:order_items')) {
            $itemTable = 'order_items';
            $fk = 'order_id';
        }

        if ($itemTable !== null && isset($row['id'])) {
            $items = [];
            foreach ($this->tables[$itemTable] ?? [] as $item) {
                if ((string) ($item[$fk] ?? '') !== (string) $row['id']) {
                    continue;
                }
                if (str_contains($select, 'product:products')) {
                    foreach ($this->tables['products'] ?? [] as $p) {
                        if ((string) $p['id'] === (string) ($item['product_id'] ?? '')) {
                            $item['product'] = $p;
                            break;
                        }
                    }
                }
                $items[] = $item;
            }
            $row['items'] = $items;
        }

        return $row;
    }
}
