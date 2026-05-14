package main

import (
	"fmt"
	"strings"
)

func magentoTableName(tablePrefix, tableName string) (string, error) {
	tablePrefix, err := normalizeMagentoTablePrefix(tablePrefix)
	if err != nil {
		return "", err
	}

	return "`" + tablePrefix + tableName + "`", nil
}

func normalizeMagentoTablePrefix(tablePrefix string) (string, error) {
	tablePrefix = strings.TrimSpace(tablePrefix)
	for _, r := range tablePrefix {
		if r >= 'a' && r <= 'z' {
			continue
		}
		if r >= 'A' && r <= 'Z' {
			continue
		}
		if r >= '0' && r <= '9' {
			continue
		}
		if r == '_' {
			continue
		}
		return "", fmt.Errorf("invalid magento table prefix %q", tablePrefix)
	}
	return tablePrefix, nil
}

func sqlPlaceholders(count int) string {
	if count <= 0 {
		return ""
	}

	placeholders := make([]string, count)
	for i := range placeholders {
		placeholders[i] = "?"
	}
	return strings.Join(placeholders, ", ")
}

func filterEmptyStrings(values []string) []string {
	result := make([]string, 0, len(values))
	for _, value := range values {
		if value == "" {
			continue
		}
		result = append(result, value)
	}
	return result
}

func splitCommaSeparatedValues(value string) []string {
	return filterEmptyStrings(strings.Split(value, ","))
}

func sqlAndConditions(conditions []string) string {
	return strings.Join(conditions, " AND ")
}
