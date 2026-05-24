package cache_hash

import (
	"crypto/md5"
	"fmt"
	"strings"

	"github.com/zeebo/xxh3"
)

const (
	CacheHashAlgorithmMD5  = "md5"
	CacheHashAlgorithmXXH3 = "xxh3"
)

func NormalizeCacheHashAlgorithm(value string) (string, error) {
	algorithm := strings.ToLower(strings.TrimSpace(value))
	switch algorithm {
	case "":
		return CacheHashAlgorithmMD5, nil
	case CacheHashAlgorithmMD5, CacheHashAlgorithmXXH3:
		return algorithm, nil
	default:
		return "", fmt.Errorf("unsupported cache hash algorithm %q", value)
	}
}

func HashStringHex(data string, algorithm string) (string, error) {
	normalizedAlgorithm, err := NormalizeCacheHashAlgorithm(algorithm)
	if err != nil {
		return "", err
	}

	switch normalizedAlgorithm {
	case CacheHashAlgorithmXXH3:
		return fmt.Sprintf("%016x", xxh3.HashString(data)), nil
	case CacheHashAlgorithmMD5:
		hash := md5.Sum([]byte(data))
		return fmt.Sprintf("%x", hash[:]), nil
	default:
		return "", fmt.Errorf("unsupported cache hash algorithm %q", algorithm)
	}
}

func HashBytesHex(data []byte, algorithm string) (string, error) {
	normalizedAlgorithm, err := NormalizeCacheHashAlgorithm(algorithm)
	if err != nil {
		return "", err
	}

	switch normalizedAlgorithm {
	case CacheHashAlgorithmXXH3:
		return fmt.Sprintf("%016x", xxh3.Hash(data)), nil
	case CacheHashAlgorithmMD5:
		hash := md5.Sum(data)
		return fmt.Sprintf("%x", hash[:]), nil
	default:
		return "", fmt.Errorf("unsupported cache hash algorithm %q", algorithm)
	}
}
