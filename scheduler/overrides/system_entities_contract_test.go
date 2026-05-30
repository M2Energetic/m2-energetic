package overrides

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

func TestSystemEntitiesProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("..", "testdata", "system_entities_provider", "fixture.json")
	fixture := loadSystemEntitiesProviderFixture(t, fixturePath)

	db, state := helper.OpenQuerySequenceTestDB(t, SystemEntitiesFixtureQueries(fixture))
	defer db.Close()

	goProvider := &SystemEntitiesProvider{DB: db, TablePrefix: fixture.TablePrefix}
	goResult, err := goProvider.Provide(context.Background(), fixture.StoreID)
	if err != nil {
		t.Fatalf("unexpected Go provider error: %v", err)
	}
	state.AssertConsumed(t)

	phpResult := runPHPSystemEntitiesProviderContract(t, fixturePath)
	goJSONResult := helper.CanonicalJSONValue(t, goResult)
	if !reflect.DeepEqual(goJSONResult, phpResult) {
		t.Fatalf("PHP and Go system entities differ\nGo:  %s\nPHP: %s", helper.PrettyJSON(t, goJSONResult), helper.PrettyJSON(t, phpResult))
	}
}

func runPHPSystemEntitiesProviderContract(t *testing.T, fixturePath string) interface{} {
	t.Helper()

	runnerPath, err := filepath.Abs(filepath.Join("..", "testdata", "system_entities_provider", "php_contract_runner.php"))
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
	magentoRoot := helper.FindMagentoRoot(t)

	cmd := exec.Command("php", runnerPath, absFixturePath, magentoRoot, moduleRoot)
	cmd.Env = append(os.Environ(), "XDEBUG_MODE=off")
	output, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("PHP contract runner failed: %v\n%s", err, output)
	}

	var result interface{}
	if err := json.Unmarshal(output, &result); err != nil {
		t.Fatalf("failed to decode PHP contract output: %v\n%s", err, output)
	}

	return result
}

func loadSystemEntitiesProviderFixture(t *testing.T, path string) SystemEntitiesProviderFixture {
	t.Helper()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("failed to read system entities provider fixture: %v", err)
	}

	var fixture SystemEntitiesProviderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatalf("failed to decode system entities provider fixture: %v", err)
	}

	return fixture
}
