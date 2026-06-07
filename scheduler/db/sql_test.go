package db

import "testing"

func TestOneLineSQL(t *testing.T) {
	query := `
		SELECT  product_value.value
		FROM catalog_product_entity_int AS product_value
		WHERE product_value.store_id = ?
			AND product_value.attribute_code = 'two  spaces'
			AND product_value.label = "quoted  label"
			AND product_value.identifier = ` + "`quoted  identifier`" + `
		-- initiator: M2Energetic scheduler
	`

	expected := `SELECT product_value.value FROM catalog_product_entity_int AS product_value WHERE product_value.store_id = ? AND product_value.attribute_code = 'two  spaces' AND product_value.label = "quoted  label" AND product_value.identifier = ` + "`quoted  identifier`" + ` -- initiator: M2Energetic scheduler`
	if got := OneLineSQL(query); got != expected {
		t.Fatalf("unexpected one-line SQL\nexpected: %s\nactual:   %s", expected, got)
	}
}
