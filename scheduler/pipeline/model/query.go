package model

type CacheIdParts struct {
	SessionId string `yaml:"session_id" json:"session_id"`
	CacheId   string `yaml:"cache_id" json:"cache_id"`
	BindJson  string `yaml:"bind_json" json:"bind_json"`
}

type ResultProcessor func(
	queryData *QueryData,
	result []map[string]interface{},
	columns []string,
	realSQL string,
	queryTimeSec float64,
	err error,
) []QueryResult

type QueryData struct {
	Index           int
	SQLTemplate     string
	SQL             string
	Bind            map[string]interface{}
	AllTables       []string
	AllColumns      []string
	ResultType      string
	HasChildren     bool
	CacheId         string
	CacheIdParts    CacheIdParts
	ProcessResult   ResultProcessor `yaml:"-" json:"-"`
	SkipPartCache   bool
	SkipDebugOutput bool
}

type QueryResult struct {
	QueryData    *QueryData
	Rows         []map[string]interface{}
	Columns      []string
	RealSQL      string
	QueryTimeSec float64
	IsSyntetic   bool
	Err          error
}
