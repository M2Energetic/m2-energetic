package schedule

import (
	"context"
	"fmt"
	"log"
	"os"
	"path/filepath"
	"strings"
	"time"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
	"gopkg.in/yaml.v3"
)

type Schedule struct {
	RequestAttributes       ScheduleRequestAttributes `yaml:"request_attributes"`
	Inputs                  []ScheduleInput           `yaml:"inputs"`
	Queries                 []ScheduleQuery           `yaml:"queries"`
	QueriesPeriodsTemplates []QueriesPeriodTemplate   `yaml:"queries_periods_templates"`
	QueriesAttributes       QueriesAttributes         `yaml:"queries_attributes"`
}

type ScheduleRequestAttributes struct {
	URI            string `yaml:"uri"`
	FullActionName string `yaml:"full_action_name"`
	ProductType    string `yaml:"product_type"`
	IsGuest        bool   `yaml:"is_guest"`
	IsColdRequest  bool   `yaml:"is_cold_request"`
}

type ScheduleKey struct {
	ScheduleName   string
	FullActionName string
	ProductType    string
	IsGuest        bool
	IsColdRequest  bool
	IsHyva         bool
}

func (key ScheduleKey) String() string {
	userType := "customer"
	if key.IsGuest {
		userType = "guest"
	}
	cacheStatus := "warm"
	if key.IsColdRequest {
		cacheStatus = "cold"
	}
	return fmt.Sprintf(
		"%s/%s/%s/%s/%s/%s",
		key.ScheduleName,
		key.FullActionName,
		key.ProductType,
		userType,
		cacheStatus,
		map[bool]string{true: "hyva", false: "luma"}[key.IsHyva],
	)
}

type ScheduleInput struct {
	Name  string      `yaml:"name"`
	Value interface{} `yaml:"value"`
}

type ScheduleQuery struct {
	Index         *int                                  `yaml:"index"`
	ParentIndexes []int                                 `yaml:"parent_indexes"`
	HasChildren   bool                                  `yaml:"has_children"`
	SQLTemplate   string                                `yaml:"sql_template"`
	BindTemplate  map[string]pipeline.BindTemplateEntry `yaml:"bind_template"`
	Placeholders  []pipeline.PlaceholderData            `yaml:"placeholders"`
	AllTables     []string                              `yaml:"all_tables"`
	AllColumns    []string                              `yaml:"all_columns"`
	ResultType    string                                `yaml:"result_type"`
	HtmlBlock     string                                `yaml:"html_block"`
}

type QueriesPeriodTemplate struct {
	Period      int   `yaml:"period"`
	Indexes     []int `yaml:"indexes"`
	DriverIndex int   `yaml:"driver_index"`
}

type QueriesAttributes struct {
	HasProductAttributesHtmlBlock              bool `yaml:"has_product_attributes_html_block"`
	ProductAttributesHtmlBlockSqlTemplateId    int  `yaml:"product_attributes_html_block_sql_template_id"`
	HasCategoriesBreadcrumbHtmlBlock           bool `yaml:"has_categories_breadcrumb_html_block"`
	CategoriesBreadcrumbHtmlBlockSqlTemplateId int  `yaml:"categories_breadcrumb_html_block_sql_template_id"`
}

func DiscoverSchedules(dir string) (map[ScheduleKey]string, error) {
	schedules := map[ScheduleKey]string{}
	err := filepath.WalkDir(dir, func(path string, entry os.DirEntry, walkErr error) error {
		if walkErr != nil {
			return walkErr
		}
		if entry.IsDir() {
			return nil
		}
		if !isScheduleFileName(entry.Name()) {
			return nil
		}

		key, err := LoadScheduleKey(dir, path)
		if err != nil {
			return err
		}
		if existingPath, exists := schedules[key]; exists {
			return fmt.Errorf("duplicate schedule key %s for %s and %s", key.String(), existingPath, path)
		}
		schedules[key] = path
		return nil
	})
	if err != nil {
		return nil, fmt.Errorf("failed to discover schedules in %s: %w", dir, err)
	}

	if len(schedules) == 0 {
		return nil, fmt.Errorf("no schedule files found in %s", dir)
	}

	return schedules, nil
}

func LoadScheduleKey(rootDir string, schedulePath string) (ScheduleKey, error) {
	scheduleName, err := scheduleNameFromPath(rootDir, schedulePath)
	if err != nil {
		return ScheduleKey{}, err
	}

	rawSchedule, err := os.ReadFile(schedulePath)
	if err != nil {
		return ScheduleKey{}, fmt.Errorf("failed to read schedule metadata: %w", err)
	}

	var metadata struct {
		SystemConfig struct {
			MagentoMetadata struct {
				IsHyva *bool `yaml:"is_hyva"`
			} `yaml:"magento_metadata"`
		} `yaml:"system_config"`
		RequestAttributes struct {
			FullActionName string `yaml:"full_action_name"`
			ProductType    string `yaml:"product_type"`
			IsGuest        *bool  `yaml:"is_guest"`
			IsColdRequest  *bool  `yaml:"is_cold_request"`
		} `yaml:"request_attributes"`
	}
	if err := yaml.Unmarshal(rawSchedule, &metadata); err != nil {
		return ScheduleKey{}, fmt.Errorf("failed to parse schedule metadata yaml: %w", err)
	}

	fullActionName := strings.TrimSpace(metadata.RequestAttributes.FullActionName)
	if fullActionName == "" {
		return ScheduleKey{}, fmt.Errorf("schedule %s missing request_attributes.full_action_name", schedulePath)
	}
	productType := strings.TrimSpace(metadata.RequestAttributes.ProductType)
	if productType == "" {
		return ScheduleKey{}, fmt.Errorf("schedule %s missing request_attributes.product_type", schedulePath)
	}
	if metadata.RequestAttributes.IsGuest == nil {
		return ScheduleKey{}, fmt.Errorf("schedule %s missing request_attributes.is_guest", schedulePath)
	}
	if metadata.RequestAttributes.IsColdRequest == nil {
		return ScheduleKey{}, fmt.Errorf("schedule %s missing request_attributes.is_cold_request", schedulePath)
	}
	if metadata.SystemConfig.MagentoMetadata.IsHyva == nil {
		return ScheduleKey{}, fmt.Errorf("schedule %s missing system_config.magento_metadata.is_hyva", schedulePath)
	}

	return ScheduleKey{
		ScheduleName:   scheduleName,
		FullActionName: fullActionName,
		ProductType:    productType,
		IsGuest:        *metadata.RequestAttributes.IsGuest,
		IsColdRequest:  *metadata.RequestAttributes.IsColdRequest,
		IsHyva:         *metadata.SystemConfig.MagentoMetadata.IsHyva,
	}, nil
}

func LoadSchedule(schedulePath string) (Schedule, error) {
	rawSchedule, err := os.ReadFile(schedulePath)
	if err != nil {
		return Schedule{}, fmt.Errorf("failed to read schedule: %w", err)
	}

	var schedule Schedule
	if err := yaml.Unmarshal(rawSchedule, &schedule); err != nil {
		return Schedule{}, fmt.Errorf("failed to parse schedule yaml: %w", err)
	}

	return schedule, nil
}

func isScheduleFileName(name string) bool {
	ext := strings.ToLower(filepath.Ext(name))
	return ext == ".yaml" || ext == ".yml"
}

func scheduleNameFromPath(rootDir string, schedulePath string) (string, error) {
	relativePath, err := filepath.Rel(rootDir, schedulePath)
	if err != nil {
		return "", fmt.Errorf("failed to get schedule relative path for %s: %w", schedulePath, err)
	}
	if relativePath == "." || strings.HasPrefix(relativePath, ".."+string(filepath.Separator)) || relativePath == ".." {
		return "", fmt.Errorf("schedule path %s is outside schedule dir %s", schedulePath, rootDir)
	}

	parts := strings.Split(filepath.ToSlash(relativePath), "/")
	if len(parts) == 0 || strings.TrimSpace(parts[0]) == "" {
		return "", fmt.Errorf("failed to determine schedule name from %s", schedulePath)
	}
	if len(parts) == 1 {
		return strings.TrimSuffix(parts[0], filepath.Ext(parts[0])), nil
	}
	if strings.HasPrefix(parts[0], "default_") {
		if strings.TrimSpace(parts[1]) == "" {
			return "", fmt.Errorf("failed to determine default schedule schema type from %s", schedulePath)
		}
		return parts[0] + "/" + parts[1], nil
	}

	return parts[0], nil
}

func WatchScheduleFile(ctx context.Context, schedulePath string, reload func() error) {
	if !consts.EnableScheduleWatch {
		return
	}

	currentHash, err := helper.FileHash(schedulePath)
	if err != nil {
		if consts.LogPrint {
			log.Printf("schedule watch disabled for %s: %v", schedulePath, err)
		}
		return
	}

	ticker := time.NewTicker(2 * time.Second)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			newHash, err := helper.FileHash(schedulePath)
			if err != nil {
				if consts.LogPrint {
					log.Printf("schedule watch error: %v", err)
				}
				continue
			}
			if newHash == currentHash {
				continue
			}
			if consts.LogPrint {
				log.Printf("schedule change detected, re-reading %s", schedulePath)
			}
			if err := reload(); err != nil {
				if consts.LogPrint {
					log.Printf("failed to reload schedule: %v", err)
				}
				continue
			}
			currentHash = newHash
			if consts.LogPrint {
				log.Printf("reloaded schedule from %s", schedulePath)
			}
		}
	}
}
