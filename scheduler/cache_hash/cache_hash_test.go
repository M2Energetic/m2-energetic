package cache_hash

import "testing"

func TestHashStringHex(t *testing.T) {
	tests := []struct {
		name      string
		algorithm string
		value     string
		want      string
	}{
		{
			name:      "xxh3 empty matches PHP hash",
			algorithm: CacheHashAlgorithmXXH3,
			value:     "",
			want:      "2d06800538d394c2",
		},
		{
			name:      "xxh3 string matches PHP hash",
			algorithm: CacheHashAlgorithmXXH3,
			value:     "abc",
			want:      "78af5f94892f3950",
		},
		{
			name:      "md5 fallback",
			algorithm: CacheHashAlgorithmMD5,
			value:     "abc",
			want:      "900150983cd24fb0d6963f7d28e17f72",
		},
	}

	for _, tt := range tests {
		tt := tt
		t.Run(tt.name, func(t *testing.T) {
			got, err := HashStringHex(tt.value, tt.algorithm)
			if err != nil {
				t.Fatalf("unexpected hash error: %v", err)
			}
			if got != tt.want {
				t.Fatalf("unexpected hash\nwant: %s\ngot:  %s", tt.want, got)
			}
		})
	}
}

func TestNormalizeCacheHashAlgorithmDefaultsToMD5(t *testing.T) {
	algorithm, err := NormalizeCacheHashAlgorithm("")
	if err != nil {
		t.Fatalf("unexpected normalize error: %v", err)
	}
	if algorithm != CacheHashAlgorithmMD5 {
		t.Fatalf("unexpected default algorithm: %q", algorithm)
	}
}
