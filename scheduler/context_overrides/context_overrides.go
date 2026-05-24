package context_overrides

import (
	"fmt"
)

type ContextOverrides map[string]interface{}

func ApplyCurrentWebsiteOverrides(overrides ContextOverrides, websiteID *int64) error {
	if websiteID == nil {
		return nil
	}
	if *websiteID < 0 {
		return fmt.Errorf("website_id must be greater than or equal to 0")
	}

	overrides["any.current_website_id"] = *websiteID
	return nil
}

func ApplyCurrentStoreOverrides(overrides ContextOverrides, storeID *int64) error {
	if storeID == nil {
		return nil
	}
	if *storeID < 0 {
		return fmt.Errorf("store_id must be greater than or equal to 0")
	}

	overrides["any.current_store_id"] = *storeID
	return nil
}
