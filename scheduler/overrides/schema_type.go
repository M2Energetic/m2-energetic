package overrides

import (
	"bytes"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

const defaultScheduleNamePrefix = "default_"

var composerSchemaTypeProvider = composerSchemaType

var (
	composerSchemaTypeOnce   sync.Once
	cachedComposerSchemaType string
	hasComposerSchemaType    bool
)

func ApplySchemaType(ctx context.Context, db *sql.DB, parsedPayload *ParsedPayload) error {
	if parsedPayload == nil {
		return fmt.Errorf("parsed payload is required")
	}

	if parsedPayload.SchemaType == SchemaTypeAuto {
		if !strings.HasPrefix(parsedPayload.ScheduleName, defaultScheduleNamePrefix) {
			return fmt.Errorf("schema_type __auto__ is supported only for default schedules")
		}

		schemaType, err := ResolveSchemaType(ctx, db, parsedPayload.TablePrefix)
		if err != nil {
			return err
		}
		parsedPayload.SchemaType = schemaType
	}

	if strings.HasPrefix(parsedPayload.ScheduleName, defaultScheduleNamePrefix) && !strings.Contains(parsedPayload.ScheduleName, "/") {
		parsedPayload.ScheduleName += "/" + parsedPayload.SchemaType
	}

	return nil
}

func ResolveSchemaType(ctx context.Context, db *sql.DB, tablePrefix string) (string, error) {
	if schemaType, ok := composerSchemaTypeProvider(); ok {
		return schemaType, nil
	}

	if db == nil {
		return "", fmt.Errorf("db is required")
	}

	hasProductRowID, err := tableColumnExists(ctx, db, tablePrefix, "catalog_product_entity", "row_id")
	if err != nil {
		return "", err
	}
	if hasProductRowID {
		hasCompanyAdvancedCustomerEntity, err := tableExists(ctx, db, tablePrefix, "company_advanced_customer_entity")
		if err != nil {
			return "", err
		}
		if hasCompanyAdvancedCustomerEntity {
			return SchemaTypeB2B, nil
		}

		return SchemaTypeEE, nil
	}

	return SchemaTypeMagento, nil
}

func composerSchemaType() (string, bool) {
	composerSchemaTypeOnce.Do(func() {
		raw, err := os.ReadFile(filepath.Join(magento.FindMagentoRoot(), "vendor", "composer", "installed.php"))
		if err != nil {
			return
		}

		cachedComposerSchemaType, hasComposerSchemaType = schemaTypeFromComposerInstalled(raw)
	})

	return cachedComposerSchemaType, hasComposerSchemaType
}

func schemaTypeFromComposerInstalled(composerInstalled []byte) (string, bool) {
	if composerInstalledContainsPackage(composerInstalled, "mage-os/product-community-edition") {
		return SchemaTypeMageOS, true
	}
	if composerInstalledContainsPackage(composerInstalled, "magento/extension-b2b") ||
		composerInstalledContainsPackage(composerInstalled, "magento/module-company") ||
		composerInstalledContainsPackage(composerInstalled, "magento/module-shared-catalog") ||
		composerInstalledContainsPackage(composerInstalled, "magento/module-negotiable-quote") {
		return SchemaTypeB2B, true
	}
	if composerInstalledContainsPackage(composerInstalled, "magento/product-enterprise-edition") {
		return SchemaTypeEE, true
	}
	if composerInstalledContainsPackage(composerInstalled, "magento/product-community-edition") {
		return SchemaTypeMagento, true
	}

	return "", false
}

func composerInstalledContainsPackage(composerInstalled []byte, packageName string) bool {
	return bytes.Contains(composerInstalled, []byte(`'`+packageName+`'`)) ||
		bytes.Contains(composerInstalled, []byte(`"`+packageName+`"`))
}

func tableColumnExists(ctx context.Context, db *sql.DB, tablePrefix, tableName, columnName string) (bool, error) {
	rawTableName, err := rawMagentoTableName(tablePrefix, tableName)
	if err != nil {
		return false, err
	}

	var value sql.NullString
	err = schedulerdb.QueryRowContext(
		ctx,
		db,
		`
			SELECT COLUMN_NAME
			FROM INFORMATION_SCHEMA.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = ?
				AND COLUMN_NAME = ?
			LIMIT 1
			-- initiator: M2Energetic scheduler
		`,
		rawTableName,
		columnName,
	).Scan(&value)
	if errors.Is(err, sql.ErrNoRows) {
		return false, nil
	}
	if err != nil {
		return false, err
	}

	return value.Valid, nil
}

func tableExists(ctx context.Context, db *sql.DB, tablePrefix, tableName string) (bool, error) {
	rawTableName, err := rawMagentoTableName(tablePrefix, tableName)
	if err != nil {
		return false, err
	}

	var value sql.NullString
	err = schedulerdb.QueryRowContext(
		ctx,
		db,
		`
			SELECT TABLE_NAME
			FROM INFORMATION_SCHEMA.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = ?
			LIMIT 1
			-- initiator: M2Energetic scheduler
		`,
		rawTableName,
	).Scan(&value)
	if errors.Is(err, sql.ErrNoRows) {
		return false, nil
	}
	if err != nil {
		return false, err
	}

	return value.Valid, nil
}

func rawMagentoTableName(tablePrefix, tableName string) (string, error) {
	normalizedPrefix, err := magento.NormalizeMagentoTablePrefix(tablePrefix)
	if err != nil {
		return "", err
	}

	return normalizedPrefix + tableName, nil
}
