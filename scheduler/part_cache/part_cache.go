package part_cache

import (
	"context"
	"fmt"
	"log"
	"strconv"
	"strings"
	"time"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
	"github.com/elliotchance/phpserialize"
	"github.com/redis/go-redis/v9"
)

func saveRedisCacheValue(ctx context.Context, redisClient *redis.Client, key string, lifetimeSec int, value interface{}) error {
	normalized := normalizeCacheValue(value)

	// TODO: check if json.Marshal() would be faster
	// serialized, err := json.Marshal(normalized)
	serialized, err := phpserialize.Marshal(normalized, nil)
	if err != nil {
		return err
	}

	if consts.LOG_PRINT {
		log.Printf("Saving redis cache at %s\n", key)
	}

	expiration := time.Duration(0)
	if lifetimeSec > 0 {
		expiration = time.Duration(lifetimeSec) * time.Second
	}
	if err := redisClient.Set(ctx, key, string(serialized), expiration).Err(); err != nil {
		return err
	}

	if consts.LOG_PRINT {
		log.Printf("Saved redis cache at %s\n", key)
	}

	return nil
}

func normalizeCacheValue(v interface{}) interface{} {
	switch val := v.(type) {
	case map[interface{}]interface{}:
		m := map[string]interface{}{}
		for k, v2 := range val {
			m[fmt.Sprint(k)] = normalizeCacheValue(v2)
		}
		return m
	case map[string]interface{}:
		m := map[string]interface{}{}
		for k, v2 := range val {
			m[k] = normalizeCacheValue(v2)
		}
		return m
	case []interface{}:
		arr := make([]interface{}, len(val))
		for i, v2 := range val {
			arr[i] = normalizeCacheValue(v2)
		}
		return arr
	case []map[string]interface{}:
		arr := make([]interface{}, len(val))
		for i, v2 := range val {
			arr[i] = normalizeCacheValue(v2)
		}
		return arr
	default:
		return val
	}
}

func SavePartCache(ctx context.Context, redisClient *redis.Client, blueprint pipeline.PipelineBlueprint, partData map[string]interface{}, partNum int) error {
	if consts.DEBUG_SKIP_SAVE_PART_CACHE {
		return nil
	}

	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, consts.PART_DATA_KEY_SUFFIX, strconv.Itoa(partNum)),
		consts.REDIS_CACHE_LIFETIME_SEC,
		partData,
	)
}

func SavePartCacheVersion(ctx context.Context, redisClient *redis.Client, blueprint pipeline.PipelineBlueprint, version int) error {
	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, consts.PART_DATA_VERSION_KEY_SUFFIX),
		consts.REDIS_CACHE_LIFETIME_SEC,
		version,
	)
}

func buildRedisCacheKey(blueprint pipeline.PipelineBlueprint, suffixes ...string) string {
	sessionId := blueprint.GlobalInputs["session_id"].(string)

	return blueprint.RedisCachePrefix + strings.ToUpper(
		fmt.Sprintf(
			"%s_%s_%s",
			consts.REDIS_CACHE_TAG,
			sessionId,
			strings.Join(suffixes, "_"),
		),
	)
}
