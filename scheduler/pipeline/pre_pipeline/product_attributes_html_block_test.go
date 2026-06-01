package prepipeline

import "testing"

func TestProductAttributesHTMLBlockSQLStringList(t *testing.T) {
	got := stringList([]string{"9", "16", "5", "11"})
	want := "'9', '16', '5', '11'"

	if got != want {
		t.Fatalf("unexpected SQL string list\nwant: %s\ngot:  %s", want, got)
	}
}

func TestProductAttributesHTMLBlockSQLStringListEscapesSingleQuotes(t *testing.T) {
	got := stringList([]string{"a'b"})
	want := "'a''b'"

	if got != want {
		t.Fatalf("unexpected escaped SQL string list\nwant: %s\ngot:  %s", want, got)
	}
}
