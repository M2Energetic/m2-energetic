package system_entities_provider

import (
	"context"
	"database/sql"
	"fmt"

	"github.com/PCODE-pl/M2Energetic/scheduler/magento_utils"
)

const (
	systemEntityTypeIDCategory = 3
	SystemEntityTypeIDProduct  = 4

	SystemProductAttributeCodeManufacturer = "manufacturer"
	systemProductAttributeCodePrice        = "price"
	systemBackendTypeDecimal               = "decimal"
)

var (
	systemProductAttributeCodes = []string{
		"status",
		"visibility",
		SystemProductAttributeCodeManufacturer,
		"media_gallery",
	}
	systemCategoryAttributeCodes = []string{
		"is_active",
	}
)

type SystemEntitiesProvider struct {
	DB          *sql.DB
	TablePrefix string

	Cache *SystemEntitiesData
}

type SystemEntitiesData struct {
	Attributes SystemEntitiesAttributes `json:"attributes"`
}

type SystemEntitiesAttributes struct {
	Product                                              map[string]int64    `json:"product"`
	Category                                             map[string]int64    `json:"category"`
	UsedInProductListingAttributesIDsPerBackend          map[string][]string `json:"used_in_product_listing_attributes_ids_per_backend"`
	UsedInProductListingDecimalAttributesWithoutPriceIDs []string            `json:"used_in_product_listing_decimal_attributes_without_price_ids"`
}

func (provider *SystemEntitiesProvider) Provide(ctx context.Context) (SystemEntitiesData, error) {
	if provider == nil || provider.DB == nil {
		return SystemEntitiesData{}, fmt.Errorf("db is required")
	}
	if provider.Cache != nil {
		return *provider.Cache, nil
	}

	eavAttributeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return SystemEntitiesData{}, err
	}

	attributeCodes := append([]string{}, systemCategoryAttributeCodes...)
	attributeCodes = append(attributeCodes, systemProductAttributeCodes...)

	args := []interface{}{systemEntityTypeIDCategory, SystemEntityTypeIDProduct}
	for _, attributeCode := range attributeCodes {
		args = append(args, attributeCode)
	}

	rows, err := provider.DB.QueryContext(
		ctx,
		fmt.Sprintf(
			"SELECT entity_type_id, attribute_code, attribute_id FROM %s WHERE entity_type_id IN (?, ?) AND attribute_code IN (%s) -- initiator: M2Energetic scheduler",
			eavAttributeTable,
			magento_utils.SqlPlaceholders(len(attributeCodes)),
		),
		args...,
	)
	if err != nil {
		return SystemEntitiesData{}, err
	}
	defer rows.Close()

	productData := map[string]int64{}
	categoryData := map[string]int64{}
	for rows.Next() {
		var entityTypeID int64
		var attributeCode string
		var attributeID int64
		if err := rows.Scan(&entityTypeID, &attributeCode, &attributeID); err != nil {
			return SystemEntitiesData{}, err
		}

		switch entityTypeID {
		case systemEntityTypeIDCategory:
			categoryData[attributeCode] = attributeID
		case SystemEntityTypeIDProduct:
			productData[attributeCode] = attributeID
		}
	}
	if err := rows.Err(); err != nil {
		return SystemEntitiesData{}, err
	}

	usedInProductListingAttributesIDsPerBackend, err := provider.getUsedInProductListingAttributesIDsPerBackend(ctx, "", "")
	if err != nil {
		return SystemEntitiesData{}, err
	}

	usedInProductListingDecimalAttributesWithoutPriceIDsPerBackend, err := provider.getUsedInProductListingAttributesIDsPerBackend(
		ctx,
		systemBackendTypeDecimal,
		systemProductAttributeCodePrice,
	)
	if err != nil {
		return SystemEntitiesData{}, err
	}

	data := SystemEntitiesData{
		Attributes: SystemEntitiesAttributes{
			Product:  productData,
			Category: categoryData,
			UsedInProductListingAttributesIDsPerBackend:          usedInProductListingAttributesIDsPerBackend,
			UsedInProductListingDecimalAttributesWithoutPriceIDs: usedInProductListingDecimalAttributesWithoutPriceIDsPerBackend[systemBackendTypeDecimal],
		},
	}
	if data.Attributes.UsedInProductListingDecimalAttributesWithoutPriceIDs == nil {
		data.Attributes.UsedInProductListingDecimalAttributesWithoutPriceIDs = []string{}
	}

	provider.Cache = &data
	return data, nil
}

func (provider *SystemEntitiesProvider) getUsedInProductListingAttributesIDsPerBackend(
	ctx context.Context,
	backendType string,
	excludeAttributeCode string,
) (map[string][]string, error) {
	eavAttributeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return nil, err
	}
	catalogEavAttributeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "catalog_eav_attribute")
	if err != nil {
		return nil, err
	}

	whereParts := []string{
		"ea.entity_type_id = ?",
		"cea.used_in_product_listing = 1",
		"ea.backend_type <> 'static'",
	}
	args := []interface{}{SystemEntityTypeIDProduct}
	if excludeAttributeCode != "" {
		whereParts = append(whereParts, "ea.attribute_code <> ?")
		args = append(args, excludeAttributeCode)
	}

	rows, err := provider.DB.QueryContext(
		ctx,
		fmt.Sprintf(
			"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM %s AS ea JOIN %s AS cea ON cea.attribute_id = ea.attribute_id WHERE %s GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			eavAttributeTable,
			catalogEavAttributeTable,
			magento_utils.SqlAndConditions(whereParts),
		),
		args...,
	)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	result := map[string][]string{}
	for rows.Next() {
		var rowBackendType string
		var attributeIDs sql.NullString
		if err := rows.Scan(&rowBackendType, &attributeIDs); err != nil {
			return nil, err
		}
		if backendType != "" && rowBackendType != backendType {
			continue
		}
		result[rowBackendType] = magento_utils.SplitCommaSeparatedValues(attributeIDs.String)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	if backendType != "" {
		if _, ok := result[backendType]; !ok {
			result[backendType] = []string{}
		}
	}

	return result, nil
}
