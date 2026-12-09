package opnsense

import (
	"bytes"
	"encoding/json"
	"fmt"
)

// Validate decodes and structurally checks a response body. Unknown fields are tolerated,
// empty property names are valid JSON, a UTF-8 BOM is stripped. It returns the normalized
// payload or an error class.
func Validate(endpoint string, raw []byte) (json.RawMessage, string, string) {
	raw = bytes.TrimLeft(raw, "\xef\xbb\xbf \t\r\n")
	if len(raw) == 0 {
		return nil, ErrFormat, "empty body"
	}
	var data any
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.UseNumber()
	if err := dec.Decode(&data); err != nil {
		return nil, ErrFormat, "invalid JSON"
	}
	if obj, ok := data.(map[string]any); ok {
		if msg, ok := obj["errorMessage"].(string); ok {
			if len(msg) > 200 {
				msg = msg[:200]
			}
			return nil, ErrAPI, "api: " + msg
		}
		if obj["status"] == "failed" || obj["result"] == "failed" {
			return nil, ErrAPI, "api: status failed"
		}
	}
	if err := check(endpoint, data); err != "" {
		return nil, ErrFormat, err
	}
	return json.RawMessage(raw), "", ""
}

func check(endpoint string, data any) string {
	obj, _ := data.(map[string]any)
	switch endpoint {
	case GatewayStatus:
		return listOf(obj["items"], []string{"name"}, "items")
	case Routes:
		if list, ok := data.([]any); ok {
			return listOf(list, []string{"destination", "gateway"}, "routes")
		}
		return listOf(obj["rows"], []string{"destination", "gateway"}, "routes")
	case GatewayLog, SystemLog:
		if obj == nil {
			return "not an object"
		}
		if _, ok := obj["rows"]; !ok {
			return "missing rows"
		}
		return listOf(obj["rows"], []string{"timestamp", "line"}, "rows")
	case GatewayConfig, GroupConfig:
		return listOf(obj["rows"], []string{"name"}, "rows")
	case RoutingSettings:
		gws, _ := obj["gateways"].(map[string]any)
		if _, ok := gws["gateway_item"].(map[string]any); !ok {
			if _, ok := gws["gateway_item"].([]any); !ok {
				return "missing gateways.gateway_item"
			}
		}
		return ""
	}
	return "unknown endpoint"
}

func listOf(v any, required []string, name string) string {
	list, ok := v.([]any)
	if !ok {
		return name + " is not a list"
	}
	for i, item := range list {
		obj, ok := item.(map[string]any)
		if !ok {
			return fmt.Sprintf("%s[%d] is not an object", name, i)
		}
		for _, f := range required {
			if _, ok := obj[f]; !ok {
				return fmt.Sprintf("%s[%d] missing %s", name, i, f)
			}
		}
	}
	return ""
}
