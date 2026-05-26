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

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
	"github.com/PCODE-pl/M2Energetic/scheduler/overrides"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
	"github.com/PCODE-pl/M2Energetic/scheduler/schedule"
	_ "github.com/go-sql-driver/mysql"
	"github.com/redis/go-redis/v9"
)

func main() {
	if consts.DebugTrace {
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
			if err := f.Close(); err != nil && consts.LogPrint {
				log.Printf("failed to close trace file: %v", err)
			}
		}()
	}

	ctx := context.Background()
	log.SetFlags(log.LstdFlags | log.Lmicroseconds)

	mysqlPools := db.NewMySQLPoolRegistry(
		consts.MysqlMaxOpenConns,
		consts.MysqlMaxIdleConns,
		consts.MysqlConnMaxIdleTime,
	)
	defer mysqlPools.CloseAll()

	// disable logging output
	// log.SetOutput(io.Discard)

	scheduleDir := filepath.Join(magento.FindMagentoRoot(), "var", "energetic", "schedules")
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

	if consts.LogPrint {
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
					if consts.LogPrint {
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
						if consts.LogPrint {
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
					if consts.LogPrint {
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

	if consts.LogPrint {
		log.Printf("listening for UDP triggers on %s", udpAddr)
	}
	buffer := make([]byte, consts.UdpBufferSize)

	var debugChan chan string
	if consts.DebugExitAfterPipeline || consts.DebugExitAfterTime > 0 {
		debugChan = make(chan string, 1)
	}
	if consts.DebugExitAfterTime > 0 {
		go func() {
			timer := time.NewTimer(consts.DebugExitAfterTime)
			defer timer.Stop()

			<-timer.C
			select {
			case debugChan <- fmt.Sprintf("time limit reached after %s", consts.DebugExitAfterTime):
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
					if consts.LogPrint {
						log.Printf("debug exit requested: %s", debugReason)
					}
					return
				default:
				}
			}
			if consts.LogPrint {
				log.Printf("failed to read udp packet: %v", err)
			}
			continue
		}

		message := strings.TrimSpace(string(buffer[:n]))
		if consts.LogPrint {
			log.Printf("received udp message from %s: %s", clientAddr.String(), message)
		}

		go func(addr net.Addr, payload string) {
			pipelineFinished := false
			defer func() {
				if !consts.DebugExitAfterPipeline || !pipelineFinished {
					return
				}

				select {
				case debugChan <- fmt.Sprintf("pipeline finished for %s", addr.String()):
				default:
				}
				conn.Close()
			}()

			runCtx, cancel := context.WithTimeout(ctx, consts.ContextDeadline)
			defer cancel()

			parsedPayload, err := overrides.ParsePayload(payload)
			if err != nil {
				// if LogPrint {
				log.Printf("payload parse error for %s: %v %s", addr.String(), err, payload)
				// }
				return
			}

			contextOverrides := overrides.ContextOverrides(parsedPayload.ContextOverrides)

			// TODO: remove me
			// scheduleMu.RLock()
			// scheduleData, ok := schedules[parsedPayload.ScheduleName]
			// scheduleMu.RUnlock()
			// if !ok {
			// 	if consts.LogPrint {
			// 		log.Printf("unknown schedule %q requested by %s (available: %s)", parsedPayload.ScheduleName, addr.String(), strings.Join(getAvailableSchedules(), ", "))
			// 	}
			// 	return
			// }

			if consts.LogPrint {
				log.Printf("getting shared MySQL connection pool")
			}
			runDB, err := mysqlPools.Get(parsedPayload.MySQLConnection)
			if err != nil {
				if consts.LogPrint {
					log.Printf("failed to get shared mysql pool for %s using payload connection: %v", addr.String(), err)
				}
				return
			}
			if consts.LogPrint {
				defer db.LogMySQLPoolStats(addr.String(), runDB)
			}

			if err := overrides.ApplyCurrentWebsiteOverrides(contextOverrides, &parsedPayload); err != nil {
				if consts.LogPrint {
					log.Printf("failed to apply current website override for %s: %v", addr.String(), err)
				}
				return
			}

			if err := overrides.ApplyCurrentStoreOverrides(contextOverrides, &parsedPayload); err != nil {
				if consts.LogPrint {
					log.Printf("failed to apply current store override for %s: %v", addr.String(), err)
				}
				return
			}

			if err := overrides.ApplyCurrentProductOverrides(runCtx, runDB, contextOverrides, &parsedPayload); err != nil {
				if consts.LogPrint {
					log.Printf("failed to resolve current product for %s: %v", addr.String(), err)
				}
				return
			}

			if err := overrides.ApplyCurrentCustomerOverrides(runCtx, runDB, contextOverrides, &parsedPayload); err != nil {
				if consts.LogPrint {
					log.Printf("failed to resolve current customer for %s: %v", addr.String(), err)
				}
				return
			}

			scheduleMu.RLock()
			scheduleData, ok := schedules[parsedPayload.ScheduleName]
			scheduleMu.RUnlock()
			if !ok {
				if consts.LogPrint {
					log.Printf("unknown schedule %q requested by %s", parsedPayload.ScheduleName, addr.String())
				}
				return
			}

			buildBlueprintStartTime := time.Time{}
			if consts.LogPrint {
				buildBlueprintStartTime = time.Now()
			}
			runBlueprint, err := schedule.BuildBlueprint(
				scheduleData,
				contextOverrides,
				parsedPayload.RedisCachePrefix,
				parsedPayload.CacheHashAlgorithm,
			)
			if err != nil {
				if consts.LogPrint {
					log.Printf("failed to build blueprint with override for %s: %v", addr.String(), err)
				}
				return
			}
			// if LogPrint {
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

			if err := pipeline.RunPipeline(runCtx, runDB, runRedisClient, runBlueprint); err != nil {
				if consts.LogPrint {
					log.Printf("pipeline error for %s: %v", addr.String(), err)
				}
				return
			}
			// if LogPrint {
			log.Printf("pipeline finished for %s", addr.String())
			log.Printf("")
			// }
			if consts.DebugExitAfterPipeline {
				pipelineFinished = true
			}
		}(clientAddr, message)
	}
}
