package sql_cache_id_provider

import (
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/cache_hash"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
	"github.com/PCODE-pl/M2Energetic/scheduler/test_utils"
)

func TestSqlCacheIdProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("..", "testdata", "sql_cache_id_provider", "fixture.json")
	fixture := loadSqlCacheIDProviderFixture(t, fixturePath)
	phpResults, cacheHashAlgorithm := runPHPSqlCacheIDProviderContract(t, fixturePath)

	for _, fixtureCase := range fixture.Cases {
		fixtureCase := fixtureCase
		t.Run(fixtureCase.Name, func(t *testing.T) {
			cacheID, cacheIDParts, err := BuildCacheID(&pipeline.QueryData{
				SQL:  fixtureCase.SQL,
				Bind: fixtureCase.Bind,
			}, fixture.SessionID, true, cacheHashAlgorithm)
			if err != nil {
				t.Fatalf("unexpected Go cache ID error: %v", err)
			}

			goResult := test_utils.CanonicalJSONValue(t, sqlCacheIDProviderContractResult{
				CacheID: cacheID,
				Parts:   cacheIDParts,
			})
			phpResult, ok := phpResults[fixtureCase.Name]
			if !ok {
				t.Fatalf("missing PHP contract result for case %q", fixtureCase.Name)
			}
			if !reflect.DeepEqual(goResult, phpResult) {
				t.Fatalf("PHP and Go SQL cache ID differ\nGo:  %s\nPHP: %s", test_utils.PrettyJSON(t, goResult), test_utils.PrettyJSON(t, phpResult))
			}
		})
	}
}

type sqlCacheIDProviderFixture struct {
	SessionID string                          `json:"session_id"`
	Cases     []sqlCacheIDProviderFixtureCase `json:"cases"`
}

type sqlCacheIDProviderFixtureCase struct {
	Name string                 `json:"name"`
	SQL  string                 `json:"sql"`
	Bind map[string]interface{} `json:"bind"`
}

type sqlCacheIDProviderContractResult struct {
	CacheID string                `json:"cache_id"`
	Parts   pipeline.CacheIdParts `json:"parts"`
}

type phpSqlCacheIDProviderContractCase struct {
	Name   string      `json:"name"`
	Result interface{} `json:"result"`
}

type phpSqlCacheIDProviderContractOutput struct {
	HashAlgorithm string                              `json:"hash_algorithm"`
	Cases         []phpSqlCacheIDProviderContractCase `json:"cases"`
}

func loadSqlCacheIDProviderFixture(t *testing.T, path string) sqlCacheIDProviderFixture {
	t.Helper()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("failed to read SQL cache ID provider fixture: %v", err)
	}

	var fixture sqlCacheIDProviderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatalf("failed to decode SQL cache ID provider fixture: %v", err)
	}

	return fixture
}

func runPHPSqlCacheIDProviderContract(t *testing.T, fixturePath string) (map[string]interface{}, string) {
	t.Helper()

	runnerPath, err := filepath.Abs(filepath.Join("..", "testdata", "sql_cache_id_provider", "php_contract_runner.php"))
	if err != nil {
		t.Fatalf("failed to build PHP contract runner path: %v", err)
	}
	absFixturePath, err := filepath.Abs(fixturePath)
	if err != nil {
		t.Fatalf("failed to build fixture path: %v", err)
	}
	moduleRoot, err := filepath.Abs(filepath.Join("..", ".."))
	if err != nil {
		t.Fatalf("failed to build module root path: %v", err)
	}
	magentoRoot := test_utils.FindMagentoRoot(t)

	cmd := exec.Command("php", runnerPath, absFixturePath, magentoRoot, moduleRoot)
	output, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("PHP contract runner failed: %v\n%s", err, output)
	}

	var phpOutput phpSqlCacheIDProviderContractOutput
	if err := json.Unmarshal(output, &phpOutput); err != nil {
		t.Fatalf("failed to decode PHP contract output: %v\n%s", err, output)
	}
	cacheHashAlgorithm, err := cache_hash.NormalizeCacheHashAlgorithm(phpOutput.HashAlgorithm)
	if err != nil {
		t.Fatalf("unexpected PHP cache hash algorithm: %v", err)
	}

	results := map[string]interface{}{}
	for _, phpCase := range phpOutput.Cases {
		results[phpCase.Name] = phpCase.Result
	}

	return results, cacheHashAlgorithm
}
