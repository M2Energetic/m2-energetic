package db

import (
	"context"
	"database/sql"
	"strings"
	"unicode"
)

func QueryContext(ctx context.Context, db *sql.DB, query string, args ...interface{}) (*sql.Rows, error) {
	return db.QueryContext(ctx, OneLineSQL(query), args...)
}

func QueryRowContext(ctx context.Context, db *sql.DB, query string, args ...interface{}) *sql.Row {
	return db.QueryRowContext(ctx, OneLineSQL(query), args...)
}

func JoinSQL(lines ...string) string {
	return OneLineSQL(strings.Join(lines, "\n"))
}

func OneLineSQL(query string) string {
	var result strings.Builder
	result.Grow(len(query))

	var quote rune
	lastWasSpace := true
	runes := []rune(query)
	for i := 0; i < len(runes); i++ {
		r := runes[i]
		if quote != 0 {
			result.WriteRune(r)
			if r == quote {
				if i+1 < len(runes) && runes[i+1] == quote {
					i++
					result.WriteRune(runes[i])
					continue
				}
				quote = 0
			}
			continue
		}

		switch r {
		case '\'', '"', '`':
			quote = r
			result.WriteRune(r)
			lastWasSpace = false
		default:
			if unicode.IsSpace(r) {
				if !lastWasSpace {
					result.WriteByte(' ')
					lastWasSpace = true
				}
				continue
			}
			result.WriteRune(r)
			lastWasSpace = false
		}
	}

	return strings.TrimSpace(result.String())
}
