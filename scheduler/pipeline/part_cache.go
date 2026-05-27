package pipeline

import (
	"context"
	"fmt"
	"log"
	"strconv"
	"strings"
	"time"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/elliotchance/phpserialize"
	"github.com/redis/go-redis/v9"
)

func saveRedisCacheValue(ctx context.Context, redisClient *redis.Client, key string, lifetimeSec int, value interface{}) error {
	normalized := normalizeCacheValue(value)

	serialized, err := phpserialize.Marshal(normalized, nil)
	if err != nil {
		return err
	}

	if consts.LogPrint {
		log.Printf("Saving redis cache at %s\n", key)
	}

	expiration := time.Duration(0)
	if lifetimeSec > 0 {
		expiration = time.Duration(lifetimeSec) * time.Second
	}
	if err := redisClient.Set(ctx, key, string(serialized), expiration).Err(); err != nil {
		return err
	}

	if consts.LogPrint {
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
	case []string:
		arr := make([]interface{}, len(val))
		for i, v2 := range val {
			arr[i] = v2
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

func SavePartCache(ctx context.Context, redisClient *redis.Client, blueprint PipelineBlueprint, partData map[string]interface{}, partNum int) error {
	if consts.DebugSkipSavePartCache {
		return nil
	}

	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, consts.PartDataKeySuffix, strconv.Itoa(partNum)),
		consts.RedisCacheLifetimeSec,
		partData,
	)
}

func SavePartCacheVersion(ctx context.Context, redisClient *redis.Client, blueprint PipelineBlueprint, version int) error {
	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, consts.PartDataVersionKeySuffix),
		consts.RedisCacheLifetimeSec,
		version,
	)
}

func buildRedisCacheKey(blueprint PipelineBlueprint, suffixes ...string) string {
	sessionId := blueprint.GlobalInputs["session_id"].(string)

	return blueprint.RedisCachePrefix + strings.ToUpper(
		fmt.Sprintf(
			"%s_%s_%s",
			consts.RedisCacheTag,
			sessionId,
			strings.Join(suffixes, "_"),
		),
	)
}
