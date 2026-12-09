// Package migrations embeds the SQLite schema migrations of the collector.
package migrations

import "embed"

// FS contains NNNN_name.sql files applied in lexical order.
//
//go:embed *.sql
var FS embed.FS
