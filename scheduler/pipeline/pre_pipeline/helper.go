package prepipeline

import "strings"

func stringList(values []string) string {
	quotedValues := make([]string, 0, len(values))
	for _, value := range values {
		quotedValues = append(quotedValues, "'"+strings.ReplaceAll(value, "'", "''")+"'")
	}

	return strings.Join(quotedValues, ", ")
}
