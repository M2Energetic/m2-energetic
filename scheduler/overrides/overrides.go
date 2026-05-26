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
	return nil
}
