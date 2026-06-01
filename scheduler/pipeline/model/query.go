package model

type CacheIdParts struct {
	SessionId string `yaml:"session_id" json:"session_id"`
	CacheId   string `yaml:"cache_id" json:"cache_id"`
	BindJson  string `yaml:"bind_json" json:"bind_json"`
}

type ResultProcessor func(
	// queryData *QueryData, // TODO: remove
	result []map[string]interface{},
	columns []string,
	// realSQL string, // TODO: remove
	// queryTimeSec float64, // TODO: remove
	err error,
) []QueryResult

type QueryData struct {
	Index         int                    `yaml:"index"`
	SQLTemplate   string                 `yaml:"sql_template"`
	SQL           string                 `yaml:"sql"`
	Bind          map[string]interface{} `yaml:"bind"`
	AllTables     []string               `yaml:"all_tables"`
	AllColumns    []string               `yaml:"all_columns"`
	ResultType    string                 `yaml:"result_type"`
	HtmlBlock     string                 `yaml:"html_block,omitempty"`
	HasChildren   bool                   `yaml:"has_children"`
	CacheId       string                 `yaml:"cache_id"`
	CacheIdParts  CacheIdParts           `yaml:"cache_id_parts"`
	ProcessResult ResultProcessor        `yaml:"-" json:"-"`
	SkipPartCache bool                   `yaml:"skip_part_cache"`
	WasExecuted   bool                   `yaml:"was_executed"`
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
