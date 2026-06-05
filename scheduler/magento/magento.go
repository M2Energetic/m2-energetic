package magento

import (
	"fmt"
	"log"
	"os"
	"path/filepath"
	"strings"
)

func MagentoTableName(tablePrefix, tableName string) (string, error) {
	tablePrefix, err := NormalizeMagentoTablePrefix(tablePrefix)
	if err != nil {
		return "", err
	}

	return "`" + tablePrefix + tableName + "`", nil
}

func NormalizeMagentoTablePrefix(tablePrefix string) (string, error) {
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

func SqlPlaceholders(count int) string {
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

func SplitCommaSeparatedValues(value string) []string {
	return filterEmptyStrings(strings.Split(value, ","))
}

func SqlAndConditions(conditions []string) string {
	return strings.Join(conditions, " AND ")
}

func FindMagentoRoot() string {
	dir, err := os.Getwd()
	if err != nil {
		log.Fatalf("failed to get working directory: %v", err)
	}

	for {
		for _, packageVendor := range []string{"magento", "mage-os"} {
			resourceConnectionPath := filepath.Join(dir, "vendor", packageVendor, "framework", "App", "ResourceConnection.php")
			if _, err := os.Stat(resourceConnectionPath); err == nil {
				return dir
			}
		}

		parent := filepath.Dir(dir)
		if parent == dir {
			log.Fatalf("failed to find Magento root with vendor/magento/framework/App/ResourceConnection.php or vendor/mage-os/framework/App/ResourceConnection.php")
		}
		dir = parent
	}
}
