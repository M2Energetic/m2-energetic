package helper

import (
	"os"
)

func FileHash(path string) (string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}

	return HashBytesHex(data, CacheHashAlgorithmXXH3)
}

func ContainsInt(haystack []int, needle int) bool {
	for _, v := range haystack {
		if v == needle {
			return true
		}
	}
	return false
}

func IntersectInts(a, b []int) bool {
	for _, v := range a {
		if ContainsInt(b, v) {
			return true
		}
	}
	return false
}

func DiffInts(a, b []int) []int {
	var result []int
	for _, v := range a {
		if !ContainsInt(b, v) {
			result = append(result, v)
		}
	}
	return result
}

func UniqueInts(in []int) []int {
	seen := map[int]bool{}
	var out []int
	for _, v := range in {
		if !seen[v] {
			seen[v] = true
			out = append(out, v)
		}
	}
	return out
}

func UniqueStrings(in []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, v := range in {
		if !seen[v] {
			seen[v] = true
			out = append(out, v)
		}
	}
	return out
}
