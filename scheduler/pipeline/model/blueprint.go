package model

import "github.com/PCODE-pl/M2Energetic/scheduler/overrides"

type SQLBuilderArgs struct {
	SQLTemplate  string
	BindTemplate map[string]BindTemplateEntry
	Placeholders []PlaceholderData
}

type PlaceholderData struct {
	Placeholder   string      `yaml:"placeholder"`
	Type          string      `yaml:"type"`
	Name          string      `yaml:"name"`
	Index         int         `yaml:"index"`
	Row           int         `yaml:"row"`
	Column        string      `yaml:"column"`
	SegmentColumn string      `yaml:"segment_column"`
	SegmentValue  interface{} `yaml:"segment_value"`
}

type BindTemplateEntry struct {
	Type  string      `yaml:"type"`
	Value interface{} `yaml:"value"`
}

type TemplateQueryData struct {
	Index          int
	MissingIndexes []int
	SQLBuilderArgs SQLBuilderArgs
	AllTables      []string
	AllColumns     []string
	ResultType     string
	HtmlBlock      string
	HasChildren    bool
}

type Dependant struct {
	IsPeriod             bool
	Index                int
	MissingIndexes       []int
	SQLBuilderArgs       SQLBuilderArgs
	AllTables            []string
	AllColumns           []string
	ResultType           string
	HtmlBlock            string
	HasChildren          bool
	Period               int
	DriverIndex          int
	PeriodQueriesIndexes []int
	TemplateQueriesData  []TemplateQueryData
}

type PipelineBlueprint struct {
	Queries                                    []*QueryData
	Dependants                                 []Dependant
	GlobalInputs                               map[string]interface{}
	RedisCachePrefix                           string
	CacheHashAlgorithm                         string
	IsTablesBlacklistEnabled                   bool
	BaseLastQueryIndex                         int
	HasProductAttributesHtmlBlock              bool
	ProductAttributesHtmlBlockSqlTemplateId    int
	HasCategoriesBreadcrumbHtmlBlock           bool
	CategoriesBreadcrumbHtmlBlockSqlTemplateId int
	SystemEntitiesProvider                     *overrides.SystemEntitiesProvider
	ParsedPayload                              *overrides.ParsedPayload
}
