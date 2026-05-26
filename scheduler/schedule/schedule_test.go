package schedule

import (
	"os"
	"path/filepath"
	"testing"
)

func TestDiscoverSchedulesBuildsKeyFromPathAndRequestAttributes(t *testing.T) {
	root := t.TempDir()
	schedulePath := filepath.Join(root, "default_luma", "catalog_product_view", "bundle", "customer_cold.yaml")
	if err := os.MkdirAll(filepath.Dir(schedulePath), 0o755); err != nil {
		t.Fatalf("failed to create schedule directory: %v", err)
	}
	if err := os.WriteFile(schedulePath, []byte(`
request_attributes:
  full_action_name: catalog_product_view
  product_type: bundle
  is_guest: false
  is_cold_request: true
inputs: []
queries: []
queries_periods_templates: []
`), 0o644); err != nil {
		t.Fatalf("failed to write schedule: %v", err)
	}

	discovered, err := DiscoverSchedules(root)
	if err != nil {
		t.Fatalf("unexpected discovery error: %v", err)
	}

	key := ScheduleKey{
		ScheduleName:   "default_luma",
		FullActionName: "catalog_product_view",
		ProductType:    "bundle",
		IsGuest:        false,
		IsColdRequest:  true,
	}
	if discovered[key] != schedulePath {
		t.Fatalf("unexpected schedule path for key %s: %q", key.String(), discovered[key])
	}
}
