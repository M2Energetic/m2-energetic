package helper

import (
	"context"
	"database/sql"
	"database/sql/driver"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sync"
	"testing"
)

var registerQuerySequenceTestDBOnce sync.Once

func OpenQuerySequenceTestDB(t *testing.T, queries []QuerySequenceTestQuery) (*sql.DB, *querySequenceTestState) {
	t.Helper()

	registerQuerySequenceTestDBOnce.Do(func() {
		sql.Register("query_sequence_test", querySequenceTestDriver{})
	})

	state := &querySequenceTestState{queries: queries}
	dsn := fmt.Sprintf("%s/%p", t.Name(), state)
	querySequenceTestStates.Store(dsn, state)
	t.Cleanup(func() {
		querySequenceTestStates.Delete(dsn)
	})

	db, err := sql.Open("query_sequence_test", dsn)
	if err != nil {
		t.Fatalf("failed to open test db: %v", err)
	}
	db.SetMaxOpenConns(1)
	return db, state
}

var querySequenceTestStates sync.Map

type querySequenceTestState struct {
	mu      sync.Mutex
	queries []QuerySequenceTestQuery
	index   int
}

func (state *querySequenceTestState) next(query string, args []driver.NamedValue) (QuerySequenceTestQuery, error) {
	state.mu.Lock()
	defer state.mu.Unlock()

	if state.index >= len(state.queries) {
		return QuerySequenceTestQuery{}, fmt.Errorf("unexpected query %q", query)
	}

	expected := state.queries[state.index]
	state.index++
	if query != expected.Query {
		return QuerySequenceTestQuery{}, fmt.Errorf("unexpected query\nexpected: %s\nactual:   %s", expected.Query, query)
	}
	if !driverValuesEqual(args, expected.Args) {
		return QuerySequenceTestQuery{}, fmt.Errorf("unexpected query args\nexpected: %#v\nactual:   %#v", expected.Args, args)
	}

	return expected, nil
}

func (state *querySequenceTestState) AssertConsumed(t *testing.T) {
	t.Helper()

	state.mu.Lock()
	defer state.mu.Unlock()
	if state.index != len(state.queries) {
		t.Fatalf("expected %d queries, got %d", len(state.queries), state.index)
	}
}

type QuerySequenceTestQuery struct {
	Query   string
	Args    []driver.Value
	Columns []string
	Rows    [][]driver.Value
}

type querySequenceTestDriver struct{}

func (querySequenceTestDriver) Open(name string) (driver.Conn, error) {
	rawState, ok := querySequenceTestStates.Load(name)
	if !ok {
		return nil, fmt.Errorf("unknown query sequence test db %q", name)
	}
	return querySequenceTestConn{state: rawState.(*querySequenceTestState)}, nil
}

type querySequenceTestConn struct {
	state *querySequenceTestState
}

func (querySequenceTestConn) Prepare(string) (driver.Stmt, error) {
	return nil, fmt.Errorf("prepared statements are not supported in query sequence test driver")
}

func (querySequenceTestConn) Close() error {
	return nil
}

func (querySequenceTestConn) Begin() (driver.Tx, error) {
	return nil, fmt.Errorf("transactions are not supported in query sequence test driver")
}

func (conn querySequenceTestConn) QueryContext(_ context.Context, query string, args []driver.NamedValue) (driver.Rows, error) {
	expected, err := conn.state.next(query, args)
	if err != nil {
		return nil, err
	}
	return &querySequenceTestRows{
		columns: expected.Columns,
		rows:    expected.Rows,
	}, nil
}

type querySequenceTestRows struct {
	columns []string
	rows    [][]driver.Value
	index   int
}

func (rows *querySequenceTestRows) Columns() []string {
	return rows.columns
}

func (rows *querySequenceTestRows) Close() error {
	return nil
}

func (rows *querySequenceTestRows) Next(dest []driver.Value) error {
	if rows.index >= len(rows.rows) {
		return io.EOF
	}

	copy(dest, rows.rows[rows.index])
	rows.index++
	return nil
}

func driverValuesEqual(actual []driver.NamedValue, expected []driver.Value) bool {
	if len(actual) != len(expected) {
		return false
	}
	for i := range actual {
		if actual[i].Ordinal != i+1 || actual[i].Value != expected[i] {
			return false
		}
	}
	return true
}

func FindMagentoRoot(t *testing.T) string {
	t.Helper()

	dir, err := os.Getwd()
	if err != nil {
		t.Fatalf("failed to get working directory: %v", err)
	}

	for {
		for _, packageVendor := range []string{"magento", "mage-os"} {
			resourceConnectionPath := filepath.Join(dir, "vendor", packageVendor, "framework", "App", "ResourceConnection.php")
			if _, err := os.Stat(resourceConnectionPath); err == nil {
				return dir
			}
		}

		parent := filepath.Dir(dir)
		if parent == dir {
			t.Fatal("failed to find Magento root with vendor/magento/framework/App/ResourceConnection.php or vendor/mage-os/framework/App/ResourceConnection.php")
		}
		dir = parent
	}
}

func PrettyJSON(t *testing.T, value interface{}) string {
	t.Helper()

	encoded, err := json.MarshalIndent(value, "", "  ")
	if err != nil {
		t.Fatalf("failed to encode pretty JSON: %v", err)
	}

	return string(encoded)
}

func CanonicalJSONValue(t *testing.T, value interface{}) interface{} {
	t.Helper()

	encoded, err := json.Marshal(value)
	if err != nil {
		t.Fatalf("failed to encode canonical JSON value: %v", err)
	}

	var result interface{}
	if err := json.Unmarshal(encoded, &result); err != nil {
		t.Fatalf("failed to decode canonical JSON value: %v", err)
	}

	return result
}
