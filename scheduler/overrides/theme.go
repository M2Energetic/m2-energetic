package overrides

import (
	"context"
	"database/sql"
	"fmt"
	"strconv"
	"strings"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

const hyvaThemeConfigPath = "design/theme/theme_id"

const defaultLumaScheduleNamePrefix = "default_luma/"
const defaultHyvaScheduleNamePrefix = "default_hyva/"

type themeData struct {
	ThemeID   int64
	ParentID  *int64
	ThemePath string
}

func ApplyHyvaThemeOverrides(ctx context.Context, db *sql.DB, parsedPayload *ParsedPayload) error {
	isHyva, err := ResolveIsHyvaTheme(ctx, db, parsedPayload)
	if err != nil {
		return err
	}

	parsedPayload.IsHyva = isHyva
	if parsedPayload.IsHyva && strings.HasPrefix(parsedPayload.ScheduleName, defaultLumaScheduleNamePrefix) {
		parsedPayload.ScheduleName = defaultHyvaScheduleNamePrefix + strings.TrimPrefix(parsedPayload.ScheduleName, defaultLumaScheduleNamePrefix)
	}

	return nil
}

func ResolveIsHyvaTheme(ctx context.Context, db *sql.DB, parsedPayload *ParsedPayload) (bool, error) {
	if db == nil {
		return false, fmt.Errorf("db is required")
	}
	if parsedPayload == nil {
		return false, fmt.Errorf("parsed payload is required")
	}
	if parsedPayload.StoreID == nil {
		return false, fmt.Errorf("store_id is required")
	}

	themeID, ok, err := resolveActiveThemeID(ctx, db, parsedPayload)
	if err != nil {
		return false, err
	}
	if !ok {
		return false, fmt.Errorf("active theme is not configured for store_id %d", *parsedPayload.StoreID)
	}

	seen := map[int64]bool{}
	for depth := 0; depth < 32; depth++ {
		if seen[themeID] {
			return false, fmt.Errorf("theme parent cycle detected for theme_id %d", themeID)
		}
		seen[themeID] = true

		theme, ok, err := resolveThemeData(ctx, db, parsedPayload.TablePrefix, themeID)
		if err != nil {
			return false, err
		}
		if !ok {
			return false, fmt.Errorf("theme_id %d does not exist", themeID)
		}
		if isHyvaThemePath(theme.ThemePath) {
			return true, nil
		}
		if theme.ParentID == nil {
			return false, nil
		}

		themeID = *theme.ParentID
	}

	return false, fmt.Errorf("theme parent chain is too deep for theme_id %d", themeID)
}

func resolveActiveThemeID(ctx context.Context, db *sql.DB, parsedPayload *ParsedPayload) (int64, bool, error) {
	coreConfigDataTable, err := magento.MagentoTableName(parsedPayload.TablePrefix, "core_config_data")
	if err != nil {
		return 0, false, err
	}

	websiteID := int64(-1)
	if parsedPayload.WebsiteID != nil {
		websiteID = *parsedPayload.WebsiteID
	}

	var rawThemeID sql.NullString
	err = schedulerdb.QueryRowContext(
		ctx,
		db,
		fmt.Sprintf(
			`
				SELECT value
				FROM %s
				WHERE path = ?
					AND (
						(scope = 'stores' AND scope_id = ?)
						OR (scope = 'websites' AND scope_id = ?)
						OR (scope = 'default' AND scope_id = 0)
					)
				ORDER BY CASE scope
					WHEN 'stores' THEN 0
					WHEN 'websites' THEN 1
					ELSE 2
				END
				LIMIT 1
				-- initiator: M2Energetic scheduler
			`,
			coreConfigDataTable,
		),
		hyvaThemeConfigPath,
		*parsedPayload.StoreID,
		websiteID,
	).Scan(&rawThemeID)
	if err == sql.ErrNoRows {
		return 0, false, nil
	}
	if err != nil {
		return 0, false, err
	}
	if !rawThemeID.Valid || strings.TrimSpace(rawThemeID.String) == "" {
		return 0, false, nil
	}

	themeID, err := strconv.ParseInt(strings.TrimSpace(rawThemeID.String), 10, 64)
	if err != nil || themeID <= 0 {
		return 0, false, fmt.Errorf("invalid active theme_id %q", rawThemeID.String)
	}

	return themeID, true, nil
}

func resolveThemeData(ctx context.Context, db *sql.DB, tablePrefix string, themeID int64) (themeData, bool, error) {
	themeTable, err := magento.MagentoTableName(tablePrefix, "theme")
	if err != nil {
		return themeData{}, false, err
	}

	var result themeData
	var parentID sql.NullInt64
	err = schedulerdb.QueryRowContext(
		ctx,
		db,
		fmt.Sprintf(
			`
				SELECT theme_id, parent_id, theme_path
				FROM %s
				WHERE theme_id = ?
				LIMIT 1
				-- initiator: M2Energetic scheduler
			`,
			themeTable,
		),
		themeID,
	).Scan(&result.ThemeID, &parentID, &result.ThemePath)
	if err == sql.ErrNoRows {
		return themeData{}, false, nil
	}
	if err != nil {
		return themeData{}, false, err
	}
	if parentID.Valid {
		result.ParentID = &parentID.Int64
	}

	return result, true, nil
}

func isHyvaThemePath(themePath string) bool {
	normalized := strings.ToLower(strings.TrimSpace(themePath))
	return strings.HasPrefix(normalized, "hyva/")
}
