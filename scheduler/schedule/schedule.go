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
	Inputs                  []ScheduleInput         `yaml:"inputs"`
	Queries                 []ScheduleQuery         `yaml:"queries"`
	QueriesPeriodsTemplates []QueriesPeriodTemplate `yaml:"queries_periods_templates"`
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
}

type QueriesPeriodTemplate struct {
	Period      int   `yaml:"period"`
	Indexes     []int `yaml:"indexes"`
	DriverIndex int   `yaml:"driver_index"`
}

func DiscoverSchedules(dir string) (map[string]string, error) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, fmt.Errorf("failed to read schedules dir %s: %w", dir, err)
	}

	schedules := map[string]string{}
	for _, entry := range entries {
		if entry.IsDir() {
			continue
		}
		ext := strings.ToLower(filepath.Ext(entry.Name()))
		if ext != ".yaml" && ext != ".yml" {
			continue
		}
		name := strings.TrimSuffix(entry.Name(), ext)
		schedules[name] = filepath.Join(dir, entry.Name())
	}

	if len(schedules) == 0 {
		return nil, fmt.Errorf("no schedule files found in %s", dir)
	}

	return schedules, nil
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

func WatchScheduleFile(ctx context.Context, schedulePath string, reload func() error) {
	currentHash, err := helper.FileHash(schedulePath)
	if err != nil {
		if consts.LOG_PRINT {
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
				if consts.LOG_PRINT {
					log.Printf("schedule watch error: %v", err)
				}
				continue
			}
			if newHash == currentHash {
				continue
			}
			if consts.LOG_PRINT {
				log.Printf("schedule change detected, re-reading %s", schedulePath)
			}
			if err := reload(); err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to reload schedule: %v", err)
				}
				continue
			}
			currentHash = newHash
			if consts.LOG_PRINT {
				log.Printf("reloaded schedule from %s", schedulePath)
			}
		}
	}
}
