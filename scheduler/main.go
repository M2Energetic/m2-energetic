package main

import (
	"context"
	"fmt"
	"log"
	"net"
	"runtime/trace"

	"os"
	"path/filepath"
	"sort"
	"strings"
	"sync"
	"time"

	"github.com/PCODE-pl/M2Energetic/scheduler/blueprint"
	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/context_overrides"
	"github.com/PCODE-pl/M2Energetic/scheduler/current_customer_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/current_product_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/mysql_pool_registry"
	"github.com/PCODE-pl/M2Energetic/scheduler/part_cache"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
	"github.com/PCODE-pl/M2Energetic/scheduler/schedule"
	"github.com/PCODE-pl/M2Energetic/scheduler/sql_builder"
	"github.com/PCODE-pl/M2Energetic/scheduler/sql_cache_id_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/trigger_payload"
	_ "github.com/go-sql-driver/mysql"
	"github.com/redis/go-redis/v9"
)

func main() {
	if consts.DEBUG_TRACE {
		f, err := os.Create("trace.out")
		if err != nil {
			log.Fatalf("failed to create trace file: %v", err)
		}
		if err := trace.Start(f); err != nil {
			_ = f.Close()
			log.Fatalf("failed to start trace: %v", err)
		}
		defer func() {
			trace.Stop()
			if err := f.Close(); err != nil && consts.LOG_PRINT {
				log.Printf("failed to close trace file: %v", err)
			}
		}()
	}

	ctx := context.Background()
	log.SetFlags(log.LstdFlags | log.Lmicroseconds)

	mysqlPools := mysql_pool_registry.NewMySQLPoolRegistry(
		consts.MYSQL_MAX_OPEN_CONNS,
		consts.MYSQL_MAX_IDLE_CONNS,
		consts.MYSQL_CONN_MAX_IDLE_TIME,
	)
	defer mysqlPools.CloseAll()

	// disable logging output
	// log.SetOutput(io.Discard)

	scheduleDir := filepath.Join(".", "schedules")
	initialSchedulePaths, err := schedule.DiscoverSchedules(scheduleDir)
	if err != nil {
		log.Fatalf("failed to discover schedules: %v", err)
	}

	var scheduleMu sync.RWMutex
	schedules := map[string]schedule.Schedule{}
	schedulePaths := map[string]string{}
	watchedSchedules := map[string]bool{}
	for name, path := range initialSchedulePaths {
		loaded, err := schedule.LoadSchedule(path)
		if err != nil {
			log.Fatalf("failed to load schedule %s from %s: %v", name, path, err)
		}
		schedules[name] = loaded
		schedulePaths[name] = path
	}

	watchCtx, cancelWatch := context.WithCancel(ctx)
	defer cancelWatch()

	startScheduleWatch := func(scheduleName, schedulePath string) {
		go schedule.WatchScheduleFile(watchCtx, schedulePath, func() error {
			updatedSchedule, err := schedule.LoadSchedule(schedulePath)
			if err != nil {
				return err
			}
			scheduleMu.Lock()
			schedules[scheduleName] = updatedSchedule
			scheduleMu.Unlock()
			return nil
		})
	}

	for name, path := range schedulePaths {
		scheduleName := name
		schedulePath := path
		startScheduleWatch(scheduleName, schedulePath)
		watchedSchedules[name] = true
	}

	getAvailableSchedules := func() []string {
		scheduleMu.RLock()
		defer scheduleMu.RUnlock()
		names := make([]string, 0, len(schedulePaths))
		for name := range schedulePaths {
			names = append(names, name)
		}
		sort.Strings(names)
		return names
	}

	if consts.LOG_PRINT {
		log.Printf("loaded schedules: %s", strings.Join(getAvailableSchedules(), ", "))
	}

	go func() {
		ticker := time.NewTicker(5 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-watchCtx.Done():
				return
			case <-ticker.C:
				discovered, err := schedule.DiscoverSchedules(scheduleDir)
				if err != nil {
					if consts.LOG_PRINT {
						log.Printf("schedule rediscovery error: %v", err)
					}
					continue
				}
				for name, path := range discovered {
					scheduleMu.RLock()
					_, known := schedulePaths[name]
					scheduleMu.RUnlock()
					if known {
						continue
					}

					loaded, err := schedule.LoadSchedule(path)
					if err != nil {
						if consts.LOG_PRINT {
							log.Printf("failed to load new schedule %s from %s: %v", name, path, err)
						}
						continue
					}

					scheduleMu.Lock()
					schedules[name] = loaded
					schedulePaths[name] = path
					alreadyWatched := watchedSchedules[name]
					if !alreadyWatched {
						watchedSchedules[name] = true
						startScheduleWatch(name, path)
					}
					scheduleMu.Unlock()
					if consts.LOG_PRINT {
						log.Printf("discovered new schedule %s (available: %s)", name, strings.Join(getAvailableSchedules(), ", "))
					}
				}
			}
		}
	}()

	// TODO: add configurable listening address/port
	udpAddr := ":9444"
	conn, err := net.ListenPacket("udp", udpAddr)
	if err != nil {
		log.Fatalf("failed to listen on udp %s: %v", udpAddr, err)
	}
	defer conn.Close()

	if consts.LOG_PRINT {
		log.Printf("listening for UDP triggers on %s", udpAddr)
	}
	buffer := make([]byte, consts.UDP_BUFFER_SIZE)

	var debugChan chan string
	if consts.DEBUG_EXIT_AFTER_PIPELINE || consts.DEBUG_EXIT_AFTER_TIME > 0 {
		debugChan = make(chan string, 1)
	}
	if consts.DEBUG_EXIT_AFTER_TIME > 0 {
		go func() {
			timer := time.NewTimer(consts.DEBUG_EXIT_AFTER_TIME)
			defer timer.Stop()

			<-timer.C
			select {
			case debugChan <- fmt.Sprintf("time limit reached after %s", consts.DEBUG_EXIT_AFTER_TIME):
			default:
			}
			conn.Close()
		}()
	}

	for {
		n, clientAddr, err := conn.ReadFrom(buffer)
		if err != nil {
			if debugChan != nil {
				select {
				case debugReason := <-debugChan:
					if consts.LOG_PRINT {
						log.Printf("debug exit requested: %s", debugReason)
					}
					return
				default:
				}
			}
			if consts.LOG_PRINT {
				log.Printf("failed to read udp packet: %v", err)
			}
			continue
		}

		message := strings.TrimSpace(string(buffer[:n]))
		if consts.LOG_PRINT {
			log.Printf("received udp message from %s: %s", clientAddr.String(), message)
		}

		go func(addr net.Addr, payload string) {
			pipelineFinished := false
			defer func() {
				if !consts.DEBUG_EXIT_AFTER_PIPELINE || !pipelineFinished {
					return
				}

				select {
				case debugChan <- fmt.Sprintf("pipeline finished for %s", addr.String()):
				default:
				}
				conn.Close()
			}()

			runCtx, cancel := context.WithTimeout(ctx, consts.CONTEXT_DEADLINE)
			defer cancel()

			parsedPayload, err := trigger_payload.ParsePayload(payload)
			if err != nil {
				// if LOG_PRINT {
				log.Printf("payload parse error for %s: %v %s", addr.String(), err, payload)
				// }
				return
			}

			contextOverrides := context_overrides.ContextOverrides(parsedPayload.ContextOverrides)

			scheduleMu.RLock()
			schedule, ok := schedules[parsedPayload.ScheduleName]
			scheduleMu.RUnlock()

			if !ok {
				if consts.LOG_PRINT {
					log.Printf("unknown schedule %q requested by %s (available: %s)", parsedPayload.ScheduleName, addr.String(), strings.Join(getAvailableSchedules(), ", "))
				}
				return
			}

			if consts.LOG_PRINT {
				log.Printf("getting shared MySQL connection pool")
			}
			runDB, err := mysqlPools.Get(parsedPayload.MySQLConnection)
			if err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to get shared mysql pool for %s using payload connection: %v", addr.String(), err)
				}
				return
			}
			if consts.LOG_PRINT {
				defer mysql_pool_registry.LogMySQLPoolStats(addr.String(), runDB)
			}

			if err := context_overrides.ApplyCurrentWebsiteOverrides(contextOverrides, parsedPayload.WebsiteID); err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to apply current website override for %s: %v", addr.String(), err)
				}
				return
			}

			if err := context_overrides.ApplyCurrentStoreOverrides(contextOverrides, parsedPayload.StoreID); err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to apply current store override for %s: %v", addr.String(), err)
				}
				return
			}

			if err := current_product_provider.ApplyCurrentProductOverrides(runCtx, runDB, contextOverrides, parsedPayload.CurrentProductID, parsedPayload.TablePrefix); err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to resolve current product for %s: %v", addr.String(), err)
				}
				return
			}

			if err := current_customer_provider.ApplyCurrentCustomerOverrides(runCtx, runDB, contextOverrides, parsedPayload.SessionConnection, parsedPayload.TablePrefix); err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to resolve current customer for %s: %v", addr.String(), err)
				}
				return
			}

			buildBlueprintStartTime := time.Time{}
			if consts.LOG_PRINT {
				buildBlueprintStartTime = time.Now()
			}
			runBlueprint, err := blueprint.BuildBlueprint(
				schedule,
				contextOverrides,
				parsedPayload.RedisCachePrefix,
				parsedPayload.CacheHashAlgorithm,
			)
			if err != nil {
				if consts.LOG_PRINT {
					log.Printf("failed to build blueprint with override for %s: %v", addr.String(), err)
				}
				return
			}
			// if LOG_PRINT {
			log.Printf(
				"override blueprint built in %f seconds for %s, inputs overridden: %d, overrides: %v",
				time.Since(buildBlueprintStartTime).Seconds(),
				addr.String(),
				len(contextOverrides),
				contextOverrides,
			)
			// }

			runRedisClient := redis.NewClient(&redis.Options{
				Addr:     parsedPayload.RedisConnection.Addr,
				Password: parsedPayload.RedisConnection.Password,
				DB:       parsedPayload.RedisConnection.Database,
			})
			defer runRedisClient.Close()

			if err := pipeline.RunPipeline(runCtx, runDB, runRedisClient, runBlueprint, pipeline.RunConfig{
				NewSQLBuilder: func(sqlTemplate string, bindTemplate map[string]pipeline.BindTemplateEntry, placeholders []pipeline.PlaceholderData, inputs map[string]interface{}, results map[int][]map[string]interface{}) (pipeline.SQLBuilder, error) {
					return sql_builder.NewSQLBuilder(sqlTemplate, bindTemplate, placeholders, inputs, results)
				},
				BuildCacheID:         sql_cache_id_provider.BuildCacheID,
				SavePartCache:        part_cache.SavePartCache,
				SavePartCacheVersion: part_cache.SavePartCacheVersion,
			}); err != nil {
				if consts.LOG_PRINT {
					log.Printf("pipeline error for %s: %v", addr.String(), err)
				}
				return
			}
			// if LOG_PRINT {
			log.Printf("pipeline finished for %s", addr.String())
			log.Printf("")
			// }
			if consts.DEBUG_EXIT_AFTER_PIPELINE {
				pipelineFinished = true
			}
		}(clientAddr, message)
	}
}
