package session_decode

import (
	"bytes"
	"errors"
	"fmt"
	"strconv"
)

func ParsePHPSessionValues(data []byte) (map[string][]byte, error) {
	values := map[string][]byte{}
	offset := 0
	for offset < len(data) {
		if isASCIIWhitespaceOnly(data[offset:]) {
			break
		}

		separator := bytes.IndexByte(data[offset:], '|')
		if separator < 0 {
			return nil, fmt.Errorf("invalid php session data near offset %d", offset)
		}

		separator += offset
		key := string(data[offset:separator])
		valueStart := separator + 1
		valueEnd, err := scanPHPSerializedValue(data, valueStart)
		if err != nil {
			return nil, fmt.Errorf("invalid php session value for key %q: %w", key, err)
		}

		values[key] = data[valueStart:valueEnd]
		offset = valueEnd
	}

	return values, nil
}

func isASCIIWhitespaceOnly(data []byte) bool {
	if len(data) == 0 {
		return false
	}
	for _, b := range data {
		switch b {
		case ' ', '\t', '\n', '\r', '\v', '\f':
			continue
		default:
			return false
		}
	}
	return true
}

func scanPHPSerializedValue(data []byte, offset int) (int, error) {
	if offset >= len(data) {
		return 0, errors.New("unexpected end of serialized value")
	}

	switch data[offset] {
	case 'N':
		if offset+1 >= len(data) || data[offset+1] != ';' {
			return 0, errors.New("invalid null serialized value")
		}
		return offset + 2, nil
	case 'b', 'i', 'd', 'R', 'r':
		return scanUntilByte(data, offset, ';')
	case 's':
		return scanPHPSerializedString(data, offset)
	case 'a':
		return scanPHPSerializedArray(data, offset)
	case 'O':
		return scanPHPSerializedObject(data, offset)
	case 'C':
		return scanPHPSerializedCustomObject(data, offset)
	default:
		return 0, fmt.Errorf("unsupported serialized value type %q", data[offset])
	}
}

func scanUntilByte(data []byte, offset int, delimiter byte) (int, error) {
	idx := bytes.IndexByte(data[offset:], delimiter)
	if idx < 0 {
		return 0, fmt.Errorf("missing %q delimiter", delimiter)
	}
	return offset + idx + 1, nil
}

func scanPHPSerializedString(data []byte, offset int) (int, error) {
	if offset+2 >= len(data) || data[offset] != 's' || data[offset+1] != ':' {
		return 0, errors.New("invalid serialized string")
	}

	length, cursor, err := readPHPSerializedLength(data, offset+2)
	if err != nil {
		return 0, err
	}
	if cursor >= len(data) || data[cursor] != '"' {
		return 0, errors.New("invalid serialized string opening quote")
	}

	start := cursor + 1
	end := start + length
	if end+1 >= len(data) {
		return 0, errors.New("serialized string exceeds data length")
	}
	if data[end] != '"' || data[end+1] != ';' {
		return 0, errors.New("invalid serialized string terminator")
	}

	return end + 2, nil
}

func scanPHPSerializedArray(data []byte, offset int) (int, error) {
	count, cursor, err := readPHPSerializedCountHeader(data, offset, 'a')
	if err != nil {
		return 0, err
	}

	for i := 0; i < count*2; i++ {
		cursor, err = scanPHPSerializedValue(data, cursor)
		if err != nil {
			return 0, err
		}
	}

	if cursor >= len(data) || data[cursor] != '}' {
		return 0, errors.New("missing serialized array closing brace")
	}
	return cursor + 1, nil
}

func scanPHPSerializedObject(data []byte, offset int) (int, error) {
	cursor, err := skipPHPSerializedClassName(data, offset, 'O')
	if err != nil {
		return 0, err
	}

	propertyCount, cursor, err := readPHPSerializedLength(data, cursor)
	if err != nil {
		return 0, err
	}
	if cursor >= len(data) || data[cursor] != '{' {
		return 0, errors.New("missing serialized object opening brace")
	}
	cursor++

	for i := 0; i < propertyCount*2; i++ {
		cursor, err = scanPHPSerializedValue(data, cursor)
		if err != nil {
			return 0, err
		}
	}

	if cursor >= len(data) || data[cursor] != '}' {
		return 0, errors.New("missing serialized object closing brace")
	}
	return cursor + 1, nil
}

func scanPHPSerializedCustomObject(data []byte, offset int) (int, error) {
	cursor, err := skipPHPSerializedClassName(data, offset, 'C')
	if err != nil {
		return 0, err
	}

	dataLength, cursor, err := readPHPSerializedLength(data, cursor)
	if err != nil {
		return 0, err
	}
	if cursor >= len(data) || data[cursor] != '{' {
		return 0, errors.New("missing serialized custom object opening brace")
	}

	end := cursor + 1 + dataLength
	if end >= len(data) || data[end] != '}' {
		return 0, errors.New("invalid serialized custom object terminator")
	}
	return end + 1, nil
}

func readPHPSerializedCountHeader(data []byte, offset int, typeByte byte) (int, int, error) {
	if offset+2 >= len(data) || data[offset] != typeByte || data[offset+1] != ':' {
		return 0, 0, fmt.Errorf("invalid serialized %q header", typeByte)
	}

	count, cursor, err := readPHPSerializedLength(data, offset+2)
	if err != nil {
		return 0, 0, err
	}
	if cursor >= len(data) || data[cursor] != '{' {
		return 0, 0, fmt.Errorf("missing serialized %q opening brace", typeByte)
	}

	return count, cursor + 1, nil
}

func skipPHPSerializedClassName(data []byte, offset int, typeByte byte) (int, error) {
	if offset+2 >= len(data) || data[offset] != typeByte || data[offset+1] != ':' {
		return 0, fmt.Errorf("invalid serialized %q object header", typeByte)
	}

	classNameLength, cursor, err := readPHPSerializedLength(data, offset+2)
	if err != nil {
		return 0, err
	}
	if cursor >= len(data) || data[cursor] != '"' {
		return 0, errors.New("invalid serialized object class opening quote")
	}

	cursor++
	classNameEnd := cursor + classNameLength
	if classNameEnd >= len(data) || data[classNameEnd] != '"' {
		return 0, errors.New("invalid serialized object class terminator")
	}
	if classNameEnd+1 >= len(data) || data[classNameEnd+1] != ':' {
		return 0, errors.New("missing serialized object class separator")
	}

	return classNameEnd + 2, nil
}

func readPHPSerializedLength(data []byte, offset int) (int, int, error) {
	idx := bytes.IndexByte(data[offset:], ':')
	if idx < 0 {
		return 0, 0, errors.New("missing serialized length separator")
	}

	rawLength := string(data[offset : offset+idx])
	length, err := strconv.Atoi(rawLength)
	if err != nil {
		return 0, 0, fmt.Errorf("invalid serialized length %q", rawLength)
	}
	if length < 0 {
		return 0, 0, errors.New("serialized length cannot be negative")
	}

	return length, offset + idx + 1, nil
}
