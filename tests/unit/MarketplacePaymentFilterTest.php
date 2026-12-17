<?php
use PHPUnit\Framework\TestCase;

/** Exercises the model's grouped predicates against qualified-column fixtures.
 * This is a query-builder double, not a replacement for MySQL integration. */
class MarketplacePaymentFilterTest extends TestCase {
    public static function setUpBeforeClass(): void {
        $root = dirname(__DIR__, 2);
        if (!defined('BASEPATH')) define('BASEPATH', $root.'/system/');
        if (!class_exists('CI_Model')) eval('#[AllowDynamicProperties] class CI_Model { public $db; }');
        require_once $root.'/application/core/MY_Model.php';
        require_once $root.'/application/models/Marketplace_order_model.php';
    }

    public function testPaymentFiltersMatchDisplayedStatusAcrossOrderAndTransactionStates() {
        $model = (new ReflectionClass('Marketplace_order_model'))->newInstanceWithoutConstructor();
        $statuses = array(null, 'PENDING', 'PROCESSING', 'SUCCESSFUL', 'FAILED', 'CANCELLED', 'REFUNDED', 'OTHER');
        $filters = array('PENDING', 'PAID', 'FAILED', 'REFUNDED', 'PARTIALLY_REFUNDED', 'UNKNOWN');
        foreach ($statuses as $status) foreach (array(null, 0, 17) as $debit) {
            foreach (array('0', '100') as $amount) foreach (array('0', '40', '100') as $refund) {
                foreach (array('PENDING', 'COMPLETED') as $order_status) {
                    $order = (object)array('status' => $order_status, 'gross_amount' => '100', 'refunded_amount' => $refund,
                        'payment_status' => $status, 'payment_wallet_transaction_id' => $debit, 'payment_amount' => $amount);
                    $expected = Marketplace_order_model::payment_status($order);
                    $row = array('marketplace_orders.status' => $order_status, 'marketplace_orders.gross_amount' => '100',
                        'marketplace_orders.refunded_amount' => $refund, 'stx.id' => $status === null ? null : 1,
                        'stx.status' => $status, 'stx.wallet_transaction_id' => $debit,
                        'stx.amount' => $status === null ? null : $amount);
                    foreach ($filters as $filter) {
                        $model->db = new MarketplaceFilterDb($row);
                        $this->assertSame($expected === $filter ? 1 : 0, $model->admin_count(array('payment' => $filter)),
                            'filter='.$filter.' expected='.$expected.' state='.json_encode($row));
                    }
                }
            }
        }
    }
}

/** Small predicate-tree double retaining grouping, qualified names and SQL NULL rules. */
class MarketplaceFilterDb {
    private $row; private $nodes = array(); private $stack = array(0);
    public function __construct($row) { $this->row = $row; $this->nodes[0] = array(); }
    public function from($table) { return $this; }
    public function join($table, $on, $type = '') { return $this; }
    private function add($kind, $test) { $id = end($this->stack); $this->nodes[$id][] = array($kind, $test); return $this; }
    private function group($kind) { $id = count($this->nodes); $this->nodes[$id] = array(); $this->add($kind, array('group', $id)); $this->stack[] = $id; return $this; }
    public function group_start() { return $this->group('AND'); }
    public function or_group_start() { return $this->group('OR'); }
    public function group_end() { array_pop($this->stack); return $this; }
    public function where($key, $value = null, $escape = null) { return $this->add('AND', array('compare', $key, $value, $escape)); }
    public function or_where($key, $value = null, $escape = null) { return $this->add('OR', array('compare', $key, $value, $escape)); }
    public function where_in($key, $values) { return $this->add('AND', array('in', $key, $values)); }
    public function or_where_not_in($key, $values) { return $this->add('OR', array('not_in', $key, $values)); }
    public function count_all_results() { return $this->evaluate(0) ? 1 : 0; }
    private function evaluate($id) {
        $result = null;
        foreach ($this->nodes[$id] as $entry) {
            list($op, $test) = $entry; $value = $this->test($test);
            $result = $result === null ? $value : ($op === 'AND' ? $result && $value : $result || $value);
        }
        return $result === null ? true : $result;
    }
    private function test($test) {
        if ($test[0] === 'group') return $this->evaluate($test[1]);
        if ($test[0] === 'in' || $test[0] === 'not_in') {
            $value = $this->row[$test[1]] ?? null;
            if ($value === null) return false;
            $in = in_array($value, $test[2], true);
            return $test[0] === 'in' ? $in : !$in;
        }
        preg_match('/^(.+?)(?:\\s+(<=|>=|!=|<|>))?$/', $test[1], $match);
        $key = $match[1]; $op = $match[2] ?? '='; $left = $this->row[$key] ?? null;
        $right = $test[2];
        if ($test[3] === false && $right === null && preg_match('/^(.+?)\\s*(<=|>=|!=|<|>)\\s*(.+)$/', $test[1], $columns)) {
            $left = $this->row[trim($columns[1])] ?? null; $op = $columns[2]; $right = $this->row[trim($columns[3])] ?? null;
        } elseif ($right === null) return $op === '=' && $left === null;
        if ($left === null || $right === null) return false;
        $cmp = is_numeric($left) && is_numeric($right) ? ((float)$left <=> (float)$right) : strcmp((string)$left, (string)$right);
        switch ($op) { case '=': return $cmp === 0; case '!=': return $cmp !== 0; case '>': return $cmp > 0; case '<': return $cmp < 0; case '>=': return $cmp >= 0; case '<=': return $cmp <= 0; }
        throw new RuntimeException('Unsupported comparison');
    }
}
