package sql_cache_id_provider

import (
	"encoding/json"
	"fmt"
	"regexp"
	"sort"
	"strconv"
	"strings"

	"github.com/PCODE-pl/M2Energetic/scheduler/cache_hash"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
)

func BuildCacheID(queryData *pipeline.QueryData, sessionId string, isInTest bool, hashAlgorithm string) (string, pipeline.CacheIdParts, error) {
	cacheId := strings.ToLower(queryData.SQL)

	if !isInTest {
		// compatibility with PHP queries (after transformations in schedule data)
		cacheId = regexp.MustCompile(`not\s+(.+?)\s+is\s+null`).ReplaceAllString(cacheId, `$1 is not null`)
	}

	// replace all newlines, spaces, single quotes, double quotes and slashes with empty string
	cacheId = regexp.MustCompile(`\s+|\x00|\x0B|'|"|\\`).ReplaceAllString(cacheId, "")

	// replace duplicated IN parts
	inParts := regexp.MustCompile(`in\((.*?)\)`)
	matches := inParts.FindAllStringSubmatch(cacheId, -1)
	for _, match := range matches {
		if len(match) < 2 {
			continue
		}
		inPart := match[1]

		rawParts := strings.Split(inPart, ",")
		filteredParts := make([]string, 0, len(rawParts))
		for _, part := range rawParts {
			trimmed := strings.TrimSpace(part)
			if trimmed == "" {
				continue
			}
			filteredParts = append(filteredParts, trimmed)
		}

		if len(filteredParts) < 2 {
			continue
		}
		// if _, err := strconv.ParseFloat(filteredParts[0], 64); err == nil {
		// 	continue
		// }

		// remove duplicates
		seen := map[string]bool{}
		dedup := make([]string, 0, len(filteredParts))
		for _, part := range filteredParts {
			if seen[part] {
				continue
			}
			seen[part] = true
			dedup = append(dedup, part)
		}

		// sort as strings
		sort.Strings(dedup)

		originalInExpr := match[0]
		newInExpr := "in(" + strings.Join(dedup, ",") + ")"
		cacheId = strings.ReplaceAll(cacheId, originalInExpr, newInExpr)
	}

	bindKeys := make([]string, 0, len(queryData.Bind))
	for k := range queryData.Bind {
		bindKeys = append(bindKeys, k)
	}
	sort.Strings(bindKeys)
	cacheBind := make([]string, 0, len(bindKeys))
	for _, k := range bindKeys {
		cacheK := k
		if strings.HasPrefix(k, ":") {
			cacheK = k[1:]
		}
		bindValue := queryData.Bind[k]
		if s, ok := bindValue.(string); ok && isIntegerString(s) {
			if i, err := strconv.Atoi(s); err == nil {
				bindValue = i
			}
		}
		cacheBind = append(cacheBind, fmt.Sprintf("%s: %v", cacheK, bindValue))
	}

	bindJSON, err := json.Marshal(cacheBind)
	if err != nil {
		return "", pipeline.CacheIdParts{}, err
	}

	resultCacheId, err := cache_hash.HashStringHex(sessionId+cacheId+string(bindJSON), hashAlgorithm)
	if err != nil {
		return "", pipeline.CacheIdParts{}, err
	}

	if !isInTest {
		resultCacheId = strings.ToUpper(resultCacheId)
	}

	return resultCacheId, pipeline.CacheIdParts{SessionId: sessionId, CacheId: cacheId, BindJson: string(bindJSON)}, nil
}

func isIntegerString(value string) bool {
	if value == "" {
		return false
	}
	if value[0] == '-' {
		value = value[1:]
	}
	if value == "" {
		return false
	}
	for _, r := range value {
		if r < '0' || r > '9' {
			return false
		}
	}

	return true
}
