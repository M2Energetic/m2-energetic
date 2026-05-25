package pipeline

import (
	"fmt"
	"strings"
)

type sqlBuilder struct {
	sqlTemplateParts  []interface{}
	bindTemplateParts map[string]interface{}
}

func NewSQLBuilder(sqlTemplate string, bindTemplate map[string]BindTemplateEntry, placeholders []PlaceholderData, inputs map[string]interface{}, results map[int][]map[string]interface{}) (*sqlBuilder, error) {
	// do not use this
	// strip single quotes from '%[xxx]'
	// sqlTemplate = regexp.MustCompile("'(%\\[[^]]+\\])'").ReplaceAllString(sqlTemplate, "$1")

	sqlTemplateParts := []interface{}{}
	lastOffset := 0
	for lastOffset < len(sqlTemplate) {
		minPos := -1
		var selected PlaceholderData
		for _, ph := range placeholders {
			pos := strings.Index(sqlTemplate[lastOffset:], ph.Placeholder)
			if pos >= 0 {
				abs := lastOffset + pos
				if minPos == -1 || abs < minPos {
					minPos = abs
					selected = ph
				}
			}
		}

		if minPos != -1 {
			sqlTemplateParts = append(sqlTemplateParts, sqlTemplate[lastOffset:minPos])

			switch selected.Type {
			case "input":
				fnResult, err := inputPlaceholderValue(inputs, selected)
				if err != nil {
					return nil, err
				}
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) { return fnResult, nil })
			case "row":
				index := selected.Index
				row := selected.Row
				column := selected.Column
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return rowPlaceholderFunction(index, row, column, results)
				})
			case "rows":
				index := selected.Index
				column := selected.Column
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return rowsPlaceholderFunction(index, column, results)
				})
			case "segment":
				index := selected.Index
				column := selected.Column
				segmentColumn := selected.SegmentColumn
				segmentValue := selected.SegmentValue
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return segmentPlaceholderFunction(index, column, segmentColumn, segmentValue, results)
				})
			case "driver":
				return nil, fmt.Errorf("invalid placeholder type: driver")
			default:
				return nil, fmt.Errorf("unknown placeholder type: %s", selected.Type)
			}
			lastOffset = minPos + len(selected.Placeholder)
		} else {
			sqlTemplateParts = append(sqlTemplateParts, sqlTemplate[lastOffset:])
			lastOffset = len(sqlTemplate)
		}
	}

	bindTemplateParts := map[string]interface{}{}
	for bindKey, bindData := range bindTemplate {
		switch bindData.Type {
		case "constant":
			bindTemplateParts[bindKey] = bindData.Value
		case "input":
			index, err := findBindPlaceholderIndex(placeholders, bindData)
			if err != nil {
				return nil, err
			}
			ph := placeholders[index]
			fnResult, err := inputPlaceholderValue(inputs, ph)
			if err != nil {
				return nil, err
			}
			bindTemplateParts[bindKey] = func() (string, error) { return fnResult, nil }
		case "row":
			index, err := findBindPlaceholderIndex(placeholders, bindData)
			if err != nil {
				return nil, err
			}
			ph := placeholders[index]
			bindTemplateParts[bindKey] = func() (string, error) {
				return rowPlaceholderFunction(ph.Index, ph.Row, ph.Column, results)
			}
		case "segment", "driver", "rows":
			return nil, fmt.Errorf("invalid bind placeholder type: %s", bindData.Type)
		default:
			return nil, fmt.Errorf("unknown bind placeholder type: %s", bindData.Type)
		}
	}

	return &sqlBuilder{
		sqlTemplateParts:  sqlTemplateParts,
		bindTemplateParts: bindTemplateParts,
	}, nil
}

func (b *sqlBuilder) RenderSQL() (string, error) {
	var sb strings.Builder
	for _, part := range b.sqlTemplateParts {
		switch v := part.(type) {
		case string:
			sb.WriteString(v)
		case func() (string, error):
			val, err := v()
			if err != nil {
				return "", err
			}
			sb.WriteString(val)
		default:
			return "", fmt.Errorf("unknown sqlTemplate part type %T", v)
		}
	}
	return sb.String(), nil
}

func (b *sqlBuilder) RenderBind() (map[string]interface{}, error) {
	result := map[string]interface{}{}
	for bindKey, part := range b.bindTemplateParts {
		switch v := part.(type) {
		case string, int, int64, float64, bool:
			result[bindKey] = v
		case func() (string, error):
			val, err := v()
			if err != nil {
				return nil, err
			}
			result[bindKey] = val
		default:
			return nil, fmt.Errorf("unknown bindTemplate part type %T", v)
		}
	}
	return result, nil
}

func inputPlaceholderValue(inputs map[string]interface{}, placeholderData PlaceholderData) (string, error) {
	value, ok := inputs[placeholderData.Name]
	if !ok {
		return "", fmt.Errorf("input %s not found", placeholderData.Name)
	}

	switch v := value.(type) {
	case []interface{}:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	case []string:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	case []int64:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	default:
		return quoteValue(v), nil
	}
}

func rowPlaceholderFunction(index int, row int, column string, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	if row < 0 || row >= len(res) {
		return "", fmt.Errorf("row %d not found in results[%d]", row, index)
	}
	rowData := res[row]
	val, ok := rowData[column]
	if !ok {
		return "", fmt.Errorf("column %s not found in results[%d][%d]", column, index, row)
	}
	return quoteValue(val), nil
}

func rowsPlaceholderFunction(index int, column string, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	values := []string{}
	for _, row := range res {
		val, ok := row[column]
		if !ok {
			return "", fmt.Errorf("column %s not found in results[%d][]", column, index)
		}
		values = append(values, quoteValue(val))
	}
	return strings.Join(values, ", "), nil
}

func segmentPlaceholderFunction(index int, column, segmentColumn string, segmentValue interface{}, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	values := []string{}
	for _, row := range res {
		segmentVal, ok := row[segmentColumn]
		if !ok {
			return "", fmt.Errorf("column %s not found in results[%d][]", segmentColumn, index)
		}
		if fmt.Sprint(segmentValue) == fmt.Sprint(segmentVal) {
			val, ok := row[column]
			if !ok {
				return "", fmt.Errorf("column %s not found in results[%d][]", column, index)
			}
			values = append(values, quoteValue(val))
		}
	}
	return strings.Join(values, ", "), nil
}

func findBindPlaceholderIndex(placeholders []PlaceholderData, bindData BindTemplateEntry) (int, error) {
	for idx, ph := range placeholders {
		if fmt.Sprint(bindData.Value) == ph.Placeholder {
			return idx, nil
		}
	}
	return -1, fmt.Errorf("placeholder not found for bind %v", bindData.Value)
}
