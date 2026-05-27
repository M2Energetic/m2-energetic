package overrides

import (
	"fmt"
)

type ContextOverrides map[string]interface{}

func ApplyCurrentWebsiteOverrides(overrides ContextOverrides, parsedPayload *ParsedPayload) error {
	websiteID := parsedPayload.WebsiteID
	if websiteID == nil {
		return nil
	}
	if *websiteID < 0 {
		return fmt.Errorf("website_id must be greater than or equal to 0")
	}

	overrides["any.current_website_id"] = *websiteID
	overrides["any.current_website_code"] = parsedPayload.WebsiteCode

	return nil
}

func ApplyCurrentStoreOverrides(overrides ContextOverrides, parsedPayload *ParsedPayload) error {
	storeID := parsedPayload.StoreID
	if storeID == nil {
		return nil
	}
	if *storeID < 0 {
		return fmt.Errorf("store_id must be greater than or equal to 0")
	}

	overrides["any.current_store_id"] = *storeID
	overrides["store.store_ids.0_and_current"] = []int64{0, *storeID}
	overrides["store.store_ids.current_and_0"] = []int64{*storeID, 0}
	overrides["any.current_store_code"] = parsedPayload.StoreCode

	return nil
}
