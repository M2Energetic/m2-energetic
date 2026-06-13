package overrides

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sync"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

const defaultLumaScheduleName = "default_luma"

var mageOSSchemaTypeProvider = mageOSSchemaType

var (
	mageOSSchemaTypeOnce   sync.Once
	cachedMageOSSchemaType string
	hasMageOSSchemaType    bool
)

var mageOSDistributionNamePattern = regexp.MustCompile(`const\s+DISTRIBUTION_NAME\s*=\s*['"]Mage-OS['"]`)

func ApplySchemaType(ctx context.Context, db *sql.DB, parsedPayload *ParsedPayload) error {
	if parsedPayload == nil {
		return fmt.Errorf("parsed payload is required")
	}

	schemaType, err := ResolveSchemaType(ctx, db, parsedPayload.TablePrefix)
	if err != nil {
		return err
	}
	parsedPayload.SchemaType = schemaType

	if parsedPayload.ScheduleType == ScheduleTypeDefault {
		parsedPayload.ScheduleName = defaultLumaScheduleName + "/" + parsedPayload.SchemaType
	} else {
		parsedPayload.ScheduleName = parsedPayload.ScheduleType
	}

	return nil
}

func ResolveSchemaType(ctx context.Context, db *sql.DB, tablePrefix string) (string, error) {
	if schemaType, ok := mageOSSchemaTypeProvider(); ok {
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

func mageOSSchemaType() (string, bool) {
	mageOSSchemaTypeOnce.Do(func() {
		raw, err := os.ReadFile(filepath.Join(magento.FindMagentoRoot(), "vendor", "mage-os", "framework", "App", "ProductMetadata.php"))
		if err != nil {
			return
		}

		if mageOSDistributionNamePattern.Match(raw) {
			cachedMageOSSchemaType = SchemaTypeMageOS
			hasMageOSSchemaType = true
		}
	})

	return cachedMageOSSchemaType, hasMageOSSchemaType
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
