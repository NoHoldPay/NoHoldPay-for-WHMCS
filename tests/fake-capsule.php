<?php
/**
 * An in-memory stand-in for WHMCS\Database\Capsule.
 *
 * Its own file because a namespace declaration has to be the first statement in
 * a script, and the rest of the harness lives in the global namespace.
 *
 * Deliberately small: it implements only the surface the module actually calls.
 * A fake that grows features nothing uses is a fake that can pass tests the real
 * thing would fail. Behaviour is driven by NhpSpy so a test can make any single
 * operation fail on demand.
 */

namespace WHMCS\Database;

class Capsule
{
    public static function schema()
    {
        return new FakeSchema();
    }

    public static function table($name)
    {
        return new FakeQuery($name);
    }

    public static function connection()
    {
        return new FakeConnection();
    }

    public static function select($sql, array $bindings = array())
    {
        if (strpos($sql, 'GET_LOCK') !== false) {
            return array((object) array('got' => \NhpSpy::$lockGranted ? '1' : '0'));
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) {
            return array((object) array('released' => '1'));
        }
        if (strpos($sql, 'information_schema') !== false) {
            return array((object) array('hits' => \NhpSpy::$schemaOk ? 1 : 0));
        }

        return array();
    }
}

class FakeSchema
{
    public function hasTable($name)
    {
        return isset(\NhpFakeDb::$tables[$name]);
    }

    public function create($name, $callback)
    {
        \NhpFakeDb::$tables[$name] = array();
    }
}

class FakeConnection
{
    public function getDatabaseName()
    {
        return 'whmcs_test';
    }

    /**
     * Two real statements reach this method: the events INSERT IGNORE, and the
     * once-a-day mint-counter cleanup DELETE. Only the first is modelled - the
     * cleanup is a no-op here because no test asserts on it, and pretending
     * otherwise would let a fake grow behaviour the real thing does not have.
     */
    public function affectingStatement($sql, array $bindings = array())
    {
        if (strpos($sql, 'INSERT') === false) {
            return 0;
        }

        if (\NhpSpy::shouldFail('recordEvent')) {
            throw new \RuntimeException('simulated database failure on recordEvent');
        }

        $table = 'mod_noholdpay_events';
        foreach (\NhpFakeDb::rows($table) as $row) {
            if ($row['event_id'] === $bindings[0]) {
                return 0;
            }
        }

        \NhpFakeDb::put($table, array(
            'event_id'   => $bindings[0],
            'event'      => $bindings[1],
            'invoice_id' => $bindings[2],
            'date_added' => $bindings[3],
        ));

        return 1;
    }
}

class FakeQuery
{
    private $table;
    private $wheres = array();

    public function __construct($table)
    {
        $this->table = $table;
    }

    public function where($column, $operatorOrValue, $value = null)
    {
        $this->wheres[] = ($value === null)
            ? array($column, '=', $operatorOrValue)
            : array($column, $operatorOrValue, $value);

        return $this;
    }

    public function orderBy($column, $direction = 'asc')
    {
        return $this;
    }

    private function matching()
    {
        $out = array();
        foreach (\NhpFakeDb::rows($this->table) as $index => $row) {
            $ok = true;
            foreach ($this->wheres as $where) {
                list($column, $operator, $value) = $where;
                $actual = isset($row[$column]) ? $row[$column] : null;
                if ($operator === '=' && (string) $actual !== (string) $value) {
                    $ok = false;
                } elseif ($operator === '<' && !((string) $actual < (string) $value)) {
                    $ok = false;
                }
            }
            if ($ok) {
                $out[$index] = $row;
            }
        }

        return $out;
    }

    public function first()
    {
        $this->guard('find');
        $matching = $this->matching();

        return $matching ? (object) reset($matching) : null;
    }

    public function value($column)
    {
        $row = $this->first();

        return ($row && isset($row->$column)) ? $row->$column : null;
    }

    public function exists()
    {
        $this->guard('eventSeen');

        return (bool) $this->matching();
    }

    public function count()
    {
        return count($this->matching());
    }

    public function insert(array $row)
    {
        $this->guard('insert');
        \NhpFakeDb::put($this->table, $row);

        return true;
    }

    public function update(array $values)
    {
        $this->guard(isset($values['applied_at']) ? 'markApplied' : 'markStatus');
        foreach (array_keys($this->matching()) as $index) {
            \NhpFakeDb::$tables[$this->table][$index] = array_merge(
                \NhpFakeDb::$tables[$this->table][$index],
                $values
            );
        }

        return true;
    }

    public function delete()
    {
        foreach (array_keys($this->matching()) as $index) {
            unset(\NhpFakeDb::$tables[$this->table][$index]);
        }

        return 1;
    }

    private function guard($operation)
    {
        if (\NhpSpy::shouldFail($operation)) {
            throw new \RuntimeException('simulated database failure on ' . $operation);
        }
    }
}
