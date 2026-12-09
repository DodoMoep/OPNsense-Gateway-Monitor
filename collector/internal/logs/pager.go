// Package logs implements paginated, idempotent log retrieval (mirrors
// server/app/Ingestion/Logs/LogPager.php, ADR-0003/0004).
package logs

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"strconv"
	"strings"
	"time"

	"github.com/dodomoep/opnsense-gateway-monitor/collector/internal/opnsense"
)

const sep = "\x1f"

// Row is one log line as returned by OPNsense (unknown fields are dropped).
type Row struct {
	Timestamp   string          `json:"timestamp"`
	Facility    json.RawMessage `json:"facility,omitempty"`
	Severity    string          `json:"severity"`
	ProcessName string          `json:"process_name"`
	PID         json.RawMessage `json:"pid,omitempty"`
	Line        string          `json:"line"`
	Rnum        json.RawMessage `json:"rnum,omitempty"`
	Occurrence  int             `json:"occurrence,omitempty"`
}

func rawString(r json.RawMessage) string {
	if len(r) == 0 || string(r) == "null" {
		return ""
	}
	var s string
	if err := json.Unmarshal(r, &s); err == nil {
		return s
	}
	var n json.Number
	if err := json.Unmarshal(r, &n); err == nil {
		if i, err := n.Int64(); err == nil {
			return strconv.FormatInt(i, 10)
		}
		return n.String()
	}
	return string(r)
}

// BaseKey identifies a row without occurrence and firewall (log type prefixed).
func BaseKey(logType string, r Row) string {
	return strings.Join([]string{logType, r.Timestamp, rawString(r.Facility), r.Severity, r.ProcessName, rawString(r.PID), r.Line}, sep)
}

// Fingerprint must be byte-identical to the PHP implementation (shared test vector).
func Fingerprint(firewallID int64, logType string, r Row, occurrence int) string {
	sum := sha256.Sum256([]byte(strconv.FormatInt(firewallID, 10) + sep + BaseKey(logType, r) + sep + strconv.Itoa(occurrence)))
	return hex.EncodeToString(sum[:])
}

// Normalize returns "YYYY-MM-DDTHH:MM:SS" or "".
func Normalize(ts string) string {
	ts = strings.TrimSpace(ts)
	if len(ts) < 19 {
		return ""
	}
	if _, err := time.Parse("2006-01-02T15:04:05", strings.Replace(ts[:19], " ", "T", 1)); err != nil {
		return ""
	}
	return strings.Replace(ts[:19], " ", "T", 1)
}

// SubtractSeconds performs naive local arithmetic used for watermark cut-offs.
func SubtractSeconds(local string, seconds int) string {
	t, err := time.Parse("2006-01-02T15:04:05", Normalize(local))
	if err != nil {
		return local
	}
	return t.Add(-time.Duration(seconds) * time.Second).Format("2006-01-02T15:04:05")
}

// Window is the result of one paginated fetch.
type Window struct {
	Rows             []Row
	Pages            int
	RowsFetched      int
	ReachedWatermark bool
	ReachedEnd       bool
	Anomalies        []string
	Newest           string
	Oldest           string
	ErrorClass       string
	Error            string
	HTTPStatus       int
}

// Failed reports a failed fetch (no rows are committed then).
func (w Window) Failed() bool { return w.ErrorClass != "" }

// HasGap reports possibly missing rows between watermark and the oldest fetched row.
func (w Window) HasGap(watermark string) bool {
	return watermark != "" && !w.Failed() && !w.ReachedWatermark && w.Oldest != "" && w.Oldest > watermark
}

// PageFetcher returns one page.
type PageFetcher func(ctx context.Context, page int) opnsense.Result

type pagePayload struct {
	Rows      []Row       `json:"rows"`
	TotalRows json.Number `json:"total_rows"`
	Total     json.Number `json:"total"`
}

// Fetch implements the paging algorithm (see LogPager.php for the specification).
func Fetch(ctx context.Context, fetch PageFetcher, rowCount, maxPages int, cutoff string) Window {
	var all []Row
	w := Window{}
	prevSig := ""
	var prevPage []Row
	for page := 1; page <= maxPages; page++ {
		res := fetch(ctx, page)
		if !res.OK() {
			return Window{Pages: w.Pages, RowsFetched: w.RowsFetched, Anomalies: w.Anomalies, ErrorClass: res.ErrorClass, Error: res.Error, HTTPStatus: res.HTTPStatus}
		}
		w.Pages++
		var p pagePayload
		if err := json.Unmarshal(res.Payload, &p); err != nil {
			return Window{Pages: w.Pages, ErrorClass: opnsense.ErrFormat, Error: "log payload decode failed"}
		}
		rows := p.Rows
		w.RowsFetched += len(rows)
		if len(rows) == 0 {
			w.ReachedEnd = true
			break
		}
		sig := signature(rows)
		if sig == prevSig {
			w.Anomalies = append(w.Anomalies, fmt.Sprintf("identical_page:%d", page))
			break
		}
		prevSig = sig
		pageSize := len(rows)
		if prevPage != nil {
			shift := Overlap(prevPage, rows)
			if shift > 1 || (shift == 1 && page > 2) {
				w.Anomalies = append(w.Anomalies, fmt.Sprintf("page_shift:%d:%d", page, shift))
			}
			rows = rows[shift:]
		}
		prevPage = rows
		all = append(all, rows...)

		if oldest := oldestOf(rows); cutoff != "" && oldest != "" && oldest < cutoff {
			w.ReachedWatermark = true
			break
		}
		if pageSize < rowCount {
			w.ReachedEnd = true
			break
		}
		total := p.TotalRows
		if total == "" {
			total = p.Total
		}
		if n, err := total.Int64(); err == nil && n <= int64(page*rowCount) {
			w.ReachedEnd = true
			break
		}
		if page == maxPages {
			w.Anomalies = append(w.Anomalies, "max_pages_reached")
		}
	}
	rows := WithOccurrences(all)
	w.Oldest = oldestOf(rows)
	w.Newest = newestOf(rows)
	if !w.ReachedEnd && w.Oldest != "" {
		var kept []Row
		for _, r := range rows {
			if Normalize(r.Timestamp) != w.Oldest {
				kept = append(kept, r)
			}
		}
		if len(kept) == 0 && len(all) > 0 {
			kept = rows
			w.Anomalies = append(w.Anomalies, "single_second_window")
		}
		rows = kept
	}
	w.Rows = rows
	return w
}

// WithOccurrences numbers identical rows (newest first).
func WithOccurrences(rows []Row) []Row {
	out := make([]Row, len(rows))
	counts := map[string]int{}
	for i, r := range rows {
		k := BaseKey("", r)
		counts[k]++
		r.Occurrence = counts[k]
		out[i] = r
	}
	return out
}

// Overlap returns how many rows at the head of current repeat the tail of previous.
func Overlap(previous, current []Row) int {
	max := len(previous)
	if len(current) < max {
		max = len(current)
	}
	for k := max; k > 0; k-- {
		same := true
		tail := previous[len(previous)-k:]
		for i := 0; i < k; i++ {
			if BaseKey("", tail[i]) != BaseKey("", current[i]) {
				same = false
				break
			}
		}
		if same {
			return k
		}
	}
	return 0
}

func signature(rows []Row) string {
	h := sha256.New()
	for _, r := range rows {
		h.Write([]byte(BaseKey("", r) + "\n"))
	}
	return hex.EncodeToString(h.Sum(nil))
}

func oldestOf(rows []Row) string {
	min := ""
	for _, r := range rows {
		if ts := Normalize(r.Timestamp); ts != "" && (min == "" || ts < min) {
			min = ts
		}
	}
	return min
}

func newestOf(rows []Row) string {
	max := ""
	for _, r := range rows {
		if ts := Normalize(r.Timestamp); ts != "" && ts > max {
			max = ts
		}
	}
	return max
}
