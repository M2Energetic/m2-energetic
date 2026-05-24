package mysql_pool_registry

import (
	"database/sql"
	"log"
	"sync"
	"time"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
)

type MySQLPoolRegistry struct {
	mu              sync.Mutex
	pools           map[string]*sql.DB
	maxOpenConns    int
	maxIdleConns    int
	connMaxIdleTime time.Duration
}

func NewMySQLPoolRegistry(maxOpenConns int, maxIdleConns int, connMaxIdleTime time.Duration) *MySQLPoolRegistry {
	return &MySQLPoolRegistry{
		pools:           map[string]*sql.DB{},
		maxOpenConns:    maxOpenConns,
		maxIdleConns:    maxIdleConns,
		connMaxIdleTime: connMaxIdleTime,
	}
}

func (r *MySQLPoolRegistry) Get(dsn string) (*sql.DB, error) {
	r.mu.Lock()
	defer r.mu.Unlock()

	if db, ok := r.pools[dsn]; ok {
		return db, nil
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(r.maxOpenConns)
	db.SetMaxIdleConns(r.maxIdleConns)
	db.SetConnMaxIdleTime(r.connMaxIdleTime)

	r.pools[dsn] = db
	return db, nil
}

func (r *MySQLPoolRegistry) CloseAll() {
	r.mu.Lock()
	pools := make([]*sql.DB, 0, len(r.pools))
	for dsn, db := range r.pools {
		pools = append(pools, db)
		delete(r.pools, dsn)
	}
	r.mu.Unlock()

	for _, db := range pools {
		if err := db.Close(); err != nil && consts.LOG_PRINT {
			log.Printf("failed to close shared MySQL connection pool: %v", err)
		}
	}
}

func LogMySQLPoolStats(clientAddr string, db *sql.DB) {
	stats := db.Stats()
	log.Printf(
		"mysql pool stats for %s: open=%d in_use=%d idle=%d wait_count=%d wait_duration=%s max_open=%d max_idle_closed=%d max_idle_time_closed=%d max_lifetime_closed=%d",
		clientAddr,
		stats.OpenConnections,
		stats.InUse,
		stats.Idle,
		stats.WaitCount,
		stats.WaitDuration,
		stats.MaxOpenConnections,
		stats.MaxIdleClosed,
		stats.MaxIdleTimeClosed,
		stats.MaxLifetimeClosed,
	)
}
