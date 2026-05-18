package main

import (
	"crypto/md5"
	"encoding/json"
	"fmt"
	"regexp"
	"sort"
	"strings"
)

func buildCacheID(queryData *QueryData, sessionId string, isInTest bool) (string, CacheIdParts, error) {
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
		// s, ok := bindValue.(string)
		// if ok && isIntegerString(s) {
		// 	// convert to int
		// 	if i, err := strconv.Atoi(s); err == nil {
		// 		bindValue = i
		// 	}
		// }
		cacheBind = append(cacheBind, fmt.Sprintf("%s: %s", cacheK, bindValue))
	}

	bindJSON, err := json.Marshal(cacheBind)
	if err != nil {
		return "", CacheIdParts{}, err
	}

	// TODO: add xxh3 hashing (with fallback to md5 on PHP < 8.1)
	// @see https://php.watch/versions/8.1/xxHash
	// @see https://github.com/zeebo/xxh3
	hash := md5.Sum([]byte(sessionId + cacheId + string(bindJSON)))
	resultCacheId := fmt.Sprintf("%x", hash)

	if !isInTest {
		resultCacheId = strings.ToUpper(resultCacheId)
	}

	return resultCacheId, CacheIdParts{SessionId: sessionId, CacheId: cacheId, BindJson: string(bindJSON)}, nil
}
