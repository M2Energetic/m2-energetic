#include "sqlcacheid.h"

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

typedef struct sbuf {
    char *data;
    size_t len;
    size_t cap;
} sbuf;

typedef struct token {
    const char *ptr;
    size_t len;
} token;

typedef struct bind_ref {
    const char *key;
    size_t key_len;
    const char *value;
    size_t value_len;
} bind_ref;

typedef struct md5_ctx {
    uint32_t state[4];
    uint64_t bit_len;
    unsigned char buffer[64];
    size_t buffer_len;
} md5_ctx;

static int sbuf_init(sbuf *buf, size_t cap)
{
    if (cap < 16) {
        cap = 16;
    }

    buf->data = (char *)malloc(cap);
    if (NULL == buf->data) {
        buf->len = 0;
        buf->cap = 0;
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    buf->data[0] = '\0';
    buf->len = 0;
    buf->cap = cap;
    return SQLCACHEID_STATUS_OK;
}

static void sbuf_free(sbuf *buf)
{
    if (NULL != buf->data) {
        free(buf->data);
    }

    buf->data = NULL;
    buf->len = 0;
    buf->cap = 0;
}

static int sbuf_reserve(sbuf *buf, size_t add)
{
    size_t needed;
    size_t new_cap;
    char *new_data;

    if (add > (size_t)-1 - buf->len - 1) {
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    needed = buf->len + add + 1;
    if (needed <= buf->cap) {
        return SQLCACHEID_STATUS_OK;
    }

    new_cap = buf->cap;
    while (new_cap < needed) {
        if (new_cap > (size_t)-1 / 2) {
            new_cap = needed;
            break;
        }
        new_cap *= 2;
    }

    new_data = (char *)realloc(buf->data, new_cap);
    if (NULL == new_data) {
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    buf->data = new_data;
    buf->cap = new_cap;
    return SQLCACHEID_STATUS_OK;
}

static int sbuf_append_mem(sbuf *buf, const char *data, size_t len)
{
    int status;

    if (0 == len) {
        return SQLCACHEID_STATUS_OK;
    }

    status = sbuf_reserve(buf, len);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    memcpy(buf->data + buf->len, data, len);
    buf->len += len;
    buf->data[buf->len] = '\0';
    return SQLCACHEID_STATUS_OK;
}

static int sbuf_append_char(sbuf *buf, char c)
{
    int status = sbuf_reserve(buf, 1);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    buf->data[buf->len++] = c;
    buf->data[buf->len] = '\0';
    return SQLCACHEID_STATUS_OK;
}

static int sbuf_append_cstr(sbuf *buf, const char *data)
{
    return sbuf_append_mem(buf, data, strlen(data));
}

static void sbuf_detach(sbuf *buf, char **data, size_t *len)
{
    *data = buf->data;
    *len = buf->len;
    buf->data = NULL;
    buf->len = 0;
    buf->cap = 0;
}

static int replace_all_literal(const char *src, size_t src_len, const char *search, const char *replace, sbuf *out)
{
    size_t search_len = strlen(search);
    size_t replace_len = strlen(replace);
    size_t i = 0;
    int status;

    status = sbuf_init(out, src_len + 1);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    while (i < src_len) {
        if (search_len <= src_len - i && 0 == memcmp(src + i, search, search_len)) {
            status = sbuf_append_mem(out, replace, replace_len);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            i += search_len;
            continue;
        }

        status = sbuf_append_char(out, src[i]);
        if (SQLCACHEID_STATUS_OK != status) {
            sbuf_free(out);
            return status;
        }
        i++;
    }

    return SQLCACHEID_STATUS_OK;
}

static int matches_ascii_lower_literal(const char *src, size_t src_len, const char *literal)
{
    size_t i;
    size_t literal_len = strlen(literal);

    if (src_len < literal_len) {
        return 0;
    }

    for (i = 0; i < literal_len; i++) {
        unsigned char c = (unsigned char)src[i];
        if (c >= 'A' && c <= 'Z') {
            c = (unsigned char)(c + ('a' - 'A'));
        }
        if ((char)c != literal[i]) {
            return 0;
        }
    }

    return 1;
}

static int lower_replace_compat(const char *src, size_t src_len, sbuf *out)
{
    size_t i = 0;
    int status = sbuf_init(out, src_len + 1);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    while (i < src_len) {
        unsigned char c;

        if (matches_ascii_lower_literal(src + i, src_len - i, "ifnull")) {
            status = sbuf_append_cstr(out, "coalesce");
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            i += 6;
            continue;
        }

        if (src[i] == '!' && i + 1 < src_len && src[i + 1] == '=') {
            status = sbuf_append_cstr(out, "<>");
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            i += 2;
            continue;
        }

        c = (unsigned char)src[i];
        if (c >= 'A' && c <= 'Z') {
            c = (unsigned char)(c + ('a' - 'A'));
        }

        status = sbuf_append_char(out, (char)c);
        if (SQLCACHEID_STATUS_OK != status) {
            sbuf_free(out);
            return status;
        }
        i++;
    }

    return SQLCACHEID_STATUS_OK;
}

static int is_pcre_space(unsigned char c)
{
    return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\v' || c == '\f';
}

static int is_word_char(unsigned char c)
{
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_';
}

static int should_strip_cache_char(unsigned char c)
{
    return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\0' || c == '\v' || c == '\'' || c == '"' || c == '\\';
}

static int replace_binary_cast_and_strip(const char *src, size_t src_len, sbuf *out)
{
    size_t i = 0;
    int status = sbuf_init(out, src_len + 1);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    while (i < src_len) {
        size_t j;
        size_t group_start;
        size_t group_end;
        unsigned char c;

        if (src_len - i < 6 || 0 != memcmp(src + i, "binary", 6)) {
            c = (unsigned char)src[i++];
            if (should_strip_cache_char(c)) {
                continue;
            }
            status = sbuf_append_char(out, (char)c);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            continue;
        }

        j = i + 6;
        if (j >= src_len || !is_pcre_space((unsigned char)src[j])) {
            c = (unsigned char)src[i++];
            if (should_strip_cache_char(c)) {
                continue;
            }
            status = sbuf_append_char(out, (char)c);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            continue;
        }

        while (j < src_len && is_pcre_space((unsigned char)src[j])) {
            j++;
        }

        group_start = j;
        if (j < src_len && src[j] == '`') {
            j++;
        }

        if (j >= src_len || !is_word_char((unsigned char)src[j])) {
            c = (unsigned char)src[i++];
            if (should_strip_cache_char(c)) {
                continue;
            }
            status = sbuf_append_char(out, (char)c);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            continue;
        }

        while (j < src_len && is_word_char((unsigned char)src[j])) {
            j++;
        }
        if (j < src_len && src[j] == '`') {
            j++;
        }

        group_end = j;

        status = sbuf_append_cstr(out, "cast(");
        if (SQLCACHEID_STATUS_OK == status) {
            status = sbuf_append_mem(out, src + group_start, group_end - group_start);
        }
        if (SQLCACHEID_STATUS_OK == status) {
            status = sbuf_append_cstr(out, "asbinary)");
        }
        if (SQLCACHEID_STATUS_OK != status) {
            sbuf_free(out);
            return status;
        }

        i = group_end;
    }

    return SQLCACHEID_STATUS_OK;
}

static int token_cmp(const void *left, const void *right)
{
    const token *a = (const token *)left;
    const token *b = (const token *)right;
    size_t min_len = a->len < b->len ? a->len : b->len;
    int cmp = 0;

    if (min_len > 0) {
        cmp = memcmp(a->ptr, b->ptr, min_len);
    }
    if (0 != cmp) {
        return cmp;
    }
    if (a->len < b->len) {
        return -1;
    }
    if (a->len > b->len) {
        return 1;
    }

    return 0;
}

static int token_equals(const token *a, const token *b)
{
    return a->len == b->len && (0 == a->len || 0 == memcmp(a->ptr, b->ptr, a->len));
}

static int append_normalized_in_part(sbuf *out, const char *part, size_t part_len, int *changed)
{
    size_t i;
    size_t token_count = 0;
    size_t max_tokens = 1;
    token *tokens;
    int status;

    *changed = 0;

    for (i = 0; i < part_len; i++) {
        if (part[i] == ',') {
            max_tokens++;
        }
    }

    tokens = (token *)malloc(sizeof(token) * max_tokens);
    if (NULL == tokens) {
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    i = 0;
    while (i <= part_len) {
        size_t start = i;
        while (i < part_len && part[i] != ',') {
            i++;
        }

        if (i > start) {
            tokens[token_count].ptr = part + start;
            tokens[token_count].len = i - start;
            token_count++;
        }

        if (i == part_len) {
            break;
        }
        i++;
    }

    if (token_count < 2) {
        free(tokens);
        return sbuf_append_mem(out, part, part_len);
    }

    qsort(tokens, token_count, sizeof(token), token_cmp);

    for (i = 0; i < token_count; i++) {
        if (i > 0 && token_equals(&tokens[i], &tokens[i - 1])) {
            continue;
        }

        if (*changed) {
            status = sbuf_append_char(out, ',');
            if (SQLCACHEID_STATUS_OK != status) {
                free(tokens);
                return status;
            }
        }

        status = sbuf_append_mem(out, tokens[i].ptr, tokens[i].len);
        if (SQLCACHEID_STATUS_OK != status) {
            free(tokens);
            return status;
        }
        *changed = 1;
    }

    free(tokens);
    return SQLCACHEID_STATUS_OK;
}

static int normalize_in_parts(const char *src, size_t src_len, sbuf *out)
{
    size_t i = 0;
    int status = sbuf_init(out, src_len + 1);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    while (i < src_len) {
        size_t part_start;
        size_t part_end;

        if (src_len - i < 3 || src[i] != 'i' || src[i + 1] != 'n' || src[i + 2] != '(') {
            status = sbuf_append_char(out, src[i++]);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            continue;
        }

        part_start = i + 3;
        part_end = part_start;
        while (part_end < src_len && src[part_end] != ')') {
            part_end++;
        }

        if (part_end == src_len) {
            status = sbuf_append_mem(out, src + i, src_len - i);
            if (SQLCACHEID_STATUS_OK != status) {
                sbuf_free(out);
                return status;
            }
            break;
        }

        status = sbuf_append_cstr(out, "in(");
        if (SQLCACHEID_STATUS_OK == status) {
            int changed = 0;
            status = append_normalized_in_part(out, src + part_start, part_end - part_start, &changed);
        }
        if (SQLCACHEID_STATUS_OK == status) {
            status = sbuf_append_char(out, ')');
        }
        if (SQLCACHEID_STATUS_OK != status) {
            sbuf_free(out);
            return status;
        }

        i = part_end + 1;
    }

    return SQLCACHEID_STATUS_OK;
}

static int is_integer_string(const char *data, size_t len)
{
    size_t i = 0;

    if (0 == len) {
        return 0;
    }

    if (data[0] == '-') {
        if (1 == len) {
            return 0;
        }
        i = 1;
    }

    for (; i < len; i++) {
        if (data[i] < '0' || data[i] > '9') {
            return 0;
        }
    }

    return 1;
}

static int append_php_int_cast(sbuf *out, const char *data, size_t len)
{
    int negative;
    size_t i;
    uint64_t limit;
    uint64_t value = 0;
    int overflow = 0;
    char tmp[32];
    int written;

    if (!is_integer_string(data, len)) {
        return sbuf_append_mem(out, data, len);
    }

    negative = data[0] == '-';
    i = negative ? 1 : 0;
    limit = negative ? 9223372036854775808ULL : 9223372036854775807ULL;

    while (i < len) {
        unsigned int digit = (unsigned int)(data[i] - '0');
        if (value > (limit - digit) / 10) {
            value = limit;
            overflow = 1;
            break;
        }
        value = value * 10 + digit;
        i++;
    }

    if (overflow) {
        value = limit;
    }

    if (negative && value == 9223372036854775808ULL) {
        written = snprintf(tmp, sizeof(tmp), "-9223372036854775808");
    } else if (negative && value != 0) {
        written = snprintf(tmp, sizeof(tmp), "-%llu", (unsigned long long)value);
    } else {
        written = snprintf(tmp, sizeof(tmp), "%llu", (unsigned long long)value);
    }

    if (written < 0 || (size_t)written >= sizeof(tmp)) {
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    return sbuf_append_mem(out, tmp, (size_t)written);
}

static int append_hex4(sbuf *out, uint32_t value)
{
    static const char hex[] = "0123456789abcdef";
    char escaped[6];

    escaped[0] = '\\';
    escaped[1] = 'u';
    escaped[2] = hex[(value >> 12) & 0x0f];
    escaped[3] = hex[(value >> 8) & 0x0f];
    escaped[4] = hex[(value >> 4) & 0x0f];
    escaped[5] = hex[value & 0x0f];

    return sbuf_append_mem(out, escaped, sizeof(escaped));
}

static int decode_utf8(const unsigned char *data, size_t len, size_t pos, uint32_t *codepoint, size_t *consumed)
{
    unsigned char c = data[pos];

    if (c < 0x80) {
        *codepoint = c;
        *consumed = 1;
        return SQLCACHEID_STATUS_OK;
    }

    if (c >= 0xc2 && c <= 0xdf) {
        if (pos + 1 >= len || (data[pos + 1] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
        *codepoint = ((uint32_t)(c & 0x1f) << 6) | (uint32_t)(data[pos + 1] & 0x3f);
        *consumed = 2;
        return SQLCACHEID_STATUS_OK;
    }

    if (c == 0xe0) {
        if (pos + 2 >= len || data[pos + 1] < 0xa0 || data[pos + 1] > 0xbf || (data[pos + 2] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
    } else if (c >= 0xe1 && c <= 0xec) {
        if (pos + 2 >= len || (data[pos + 1] & 0xc0) != 0x80 || (data[pos + 2] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
    } else if (c == 0xed) {
        if (pos + 2 >= len || data[pos + 1] < 0x80 || data[pos + 1] > 0x9f || (data[pos + 2] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
    } else if (c >= 0xee && c <= 0xef) {
        if (pos + 2 >= len || (data[pos + 1] & 0xc0) != 0x80 || (data[pos + 2] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
    } else if (c == 0xf0) {
        if (pos + 3 >= len || data[pos + 1] < 0x90 || data[pos + 1] > 0xbf || (data[pos + 2] & 0xc0) != 0x80 || (data[pos + 3] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
        *codepoint = ((uint32_t)(c & 0x07) << 18) | ((uint32_t)(data[pos + 1] & 0x3f) << 12) | ((uint32_t)(data[pos + 2] & 0x3f) << 6) | (uint32_t)(data[pos + 3] & 0x3f);
        *consumed = 4;
        return SQLCACHEID_STATUS_OK;
    } else if (c >= 0xf1 && c <= 0xf3) {
        if (pos + 3 >= len || (data[pos + 1] & 0xc0) != 0x80 || (data[pos + 2] & 0xc0) != 0x80 || (data[pos + 3] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
        *codepoint = ((uint32_t)(c & 0x07) << 18) | ((uint32_t)(data[pos + 1] & 0x3f) << 12) | ((uint32_t)(data[pos + 2] & 0x3f) << 6) | (uint32_t)(data[pos + 3] & 0x3f);
        *consumed = 4;
        return SQLCACHEID_STATUS_OK;
    } else if (c == 0xf4) {
        if (pos + 3 >= len || data[pos + 1] < 0x80 || data[pos + 1] > 0x8f || (data[pos + 2] & 0xc0) != 0x80 || (data[pos + 3] & 0xc0) != 0x80) {
            return SQLCACHEID_ERROR_INVALID_UTF8;
        }
        *codepoint = ((uint32_t)(c & 0x07) << 18) | ((uint32_t)(data[pos + 1] & 0x3f) << 12) | ((uint32_t)(data[pos + 2] & 0x3f) << 6) | (uint32_t)(data[pos + 3] & 0x3f);
        *consumed = 4;
        return SQLCACHEID_STATUS_OK;
    } else {
        return SQLCACHEID_ERROR_INVALID_UTF8;
    }

    *codepoint = ((uint32_t)(c & 0x0f) << 12) | ((uint32_t)(data[pos + 1] & 0x3f) << 6) | (uint32_t)(data[pos + 2] & 0x3f);
    *consumed = 3;
    return SQLCACHEID_STATUS_OK;
}

static int json_append_string(sbuf *out, const char *data, size_t len)
{
    const unsigned char *bytes = (const unsigned char *)data;
    size_t i = 0;
    int status = sbuf_append_char(out, '"');
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    while (i < len) {
        uint32_t codepoint;
        size_t consumed;

        status = decode_utf8(bytes, len, i, &codepoint, &consumed);
        if (SQLCACHEID_STATUS_OK != status) {
            return status;
        }

        if (codepoint < 0x80) {
            switch (codepoint) {
                case '"':
                    status = sbuf_append_cstr(out, "\\\"");
                    break;
                case '\\':
                    status = sbuf_append_cstr(out, "\\\\");
                    break;
                case '\b':
                    status = sbuf_append_cstr(out, "\\b");
                    break;
                case '\t':
                    status = sbuf_append_cstr(out, "\\t");
                    break;
                case '\n':
                    status = sbuf_append_cstr(out, "\\n");
                    break;
                case '\f':
                    status = sbuf_append_cstr(out, "\\f");
                    break;
                case '\r':
                    status = sbuf_append_cstr(out, "\\r");
                    break;
                default:
                    if (codepoint < 0x20) {
                        status = append_hex4(out, codepoint);
                    } else {
                        status = sbuf_append_char(out, (char)codepoint);
                    }
                    break;
            }
        } else if (codepoint <= 0xffff) {
            status = append_hex4(out, codepoint);
        } else {
            uint32_t shifted = codepoint - 0x10000;
            uint32_t high = 0xd800 + (shifted >> 10);
            uint32_t low = 0xdc00 + (shifted & 0x3ff);
            status = append_hex4(out, high);
            if (SQLCACHEID_STATUS_OK == status) {
                status = append_hex4(out, low);
            }
        }

        if (SQLCACHEID_STATUS_OK != status) {
            return status;
        }

        i += consumed;
    }

    return sbuf_append_char(out, '"');
}

static int bind_ref_cmp(const void *left, const void *right)
{
    const bind_ref *a = (const bind_ref *)left;
    const bind_ref *b = (const bind_ref *)right;
    size_t min_len = a->key_len < b->key_len ? a->key_len : b->key_len;
    int cmp = 0;

    if (min_len > 0) {
        cmp = memcmp(a->key, b->key, min_len);
    }
    if (0 != cmp) {
        return cmp;
    }
    if (a->key_len < b->key_len) {
        return -1;
    }
    if (a->key_len > b->key_len) {
        return 1;
    }

    return 0;
}

static int build_bind_json(
    const char **bind_keys,
    const size_t *bind_key_lens,
    const char **bind_values,
    const size_t *bind_value_lens,
    size_t bind_count,
    sbuf *out
)
{
    bind_ref *refs = NULL;
    size_t i;
    int status;

    status = sbuf_init(out, bind_count * 24 + 2);
    if (SQLCACHEID_STATUS_OK != status) {
        return status;
    }

    status = sbuf_append_char(out, '[');
    if (SQLCACHEID_STATUS_OK != status) {
        sbuf_free(out);
        return status;
    }

    if (bind_count > 0) {
        refs = (bind_ref *)malloc(sizeof(bind_ref) * bind_count);
        if (NULL == refs) {
            sbuf_free(out);
            return SQLCACHEID_ERROR_ALLOCATION;
        }

        for (i = 0; i < bind_count; i++) {
            refs[i].key = bind_keys[i];
            refs[i].key_len = bind_key_lens[i];
            refs[i].value = bind_values[i];
            refs[i].value_len = bind_value_lens[i];
        }

        qsort(refs, bind_count, sizeof(bind_ref), bind_ref_cmp);
    }

    for (i = 0; i < bind_count; i++) {
        sbuf item;
        const char *cache_key = refs[i].key;
        size_t cache_key_len = refs[i].key_len;

        if (i > 0) {
            status = sbuf_append_char(out, ',');
            if (SQLCACHEID_STATUS_OK != status) {
                free(refs);
                sbuf_free(out);
                return status;
            }
        }

        if (cache_key_len > 0 && cache_key[0] == ':') {
            cache_key++;
            cache_key_len--;
        }

        status = sbuf_init(&item, cache_key_len + refs[i].value_len + 3);
        if (SQLCACHEID_STATUS_OK != status) {
            free(refs);
            sbuf_free(out);
            return status;
        }

        status = sbuf_append_mem(&item, cache_key, cache_key_len);
        if (SQLCACHEID_STATUS_OK == status) {
            status = sbuf_append_cstr(&item, ": ");
        }
        if (SQLCACHEID_STATUS_OK == status) {
            status = append_php_int_cast(&item, refs[i].value, refs[i].value_len);
        }
        if (SQLCACHEID_STATUS_OK == status) {
            status = json_append_string(out, item.data, item.len);
        }

        sbuf_free(&item);

        if (SQLCACHEID_STATUS_OK != status) {
            free(refs);
            sbuf_free(out);
            return status;
        }
    }

    free(refs);

    status = sbuf_append_char(out, ']');
    if (SQLCACHEID_STATUS_OK != status) {
        sbuf_free(out);
        return status;
    }

    return SQLCACHEID_STATUS_OK;
}

#define MD5_LEFTROTATE(x, c) (((x) << (c)) | ((x) >> (32 - (c))))

static void md5_transform(md5_ctx *ctx, const unsigned char block[64])
{
    static const uint32_t r[] = {
        7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22, 7, 12, 17, 22,
        5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20, 5, 9, 14, 20,
        4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23, 4, 11, 16, 23,
        6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21, 6, 10, 15, 21
    };
    static const uint32_t k[] = {
        0xd76aa478, 0xe8c7b756, 0x242070db, 0xc1bdceee,
        0xf57c0faf, 0x4787c62a, 0xa8304613, 0xfd469501,
        0x698098d8, 0x8b44f7af, 0xffff5bb1, 0x895cd7be,
        0x6b901122, 0xfd987193, 0xa679438e, 0x49b40821,
        0xf61e2562, 0xc040b340, 0x265e5a51, 0xe9b6c7aa,
        0xd62f105d, 0x02441453, 0xd8a1e681, 0xe7d3fbc8,
        0x21e1cde6, 0xc33707d6, 0xf4d50d87, 0x455a14ed,
        0xa9e3e905, 0xfcefa3f8, 0x676f02d9, 0x8d2a4c8a,
        0xfffa3942, 0x8771f681, 0x6d9d6122, 0xfde5380c,
        0xa4beea44, 0x4bdecfa9, 0xf6bb4b60, 0xbebfbc70,
        0x289b7ec6, 0xeaa127fa, 0xd4ef3085, 0x04881d05,
        0xd9d4d039, 0xe6db99e5, 0x1fa27cf8, 0xc4ac5665,
        0xf4292244, 0x432aff97, 0xab9423a7, 0xfc93a039,
        0x655b59c3, 0x8f0ccc92, 0xffeff47d, 0x85845dd1,
        0x6fa87e4f, 0xfe2ce6e0, 0xa3014314, 0x4e0811a1,
        0xf7537e82, 0xbd3af235, 0x2ad7d2bb, 0xeb86d391
    };
    uint32_t w[16];
    uint32_t a = ctx->state[0];
    uint32_t b = ctx->state[1];
    uint32_t c = ctx->state[2];
    uint32_t d = ctx->state[3];
    uint32_t f;
    uint32_t g;
    uint32_t temp;
    size_t i;

    for (i = 0; i < 16; i++) {
        w[i] = (uint32_t)block[i * 4]
            | ((uint32_t)block[i * 4 + 1] << 8)
            | ((uint32_t)block[i * 4 + 2] << 16)
            | ((uint32_t)block[i * 4 + 3] << 24);
    }

    for (i = 0; i < 64; i++) {
        if (i < 16) {
            f = (b & c) | ((~b) & d);
            g = (uint32_t)i;
        } else if (i < 32) {
            f = (d & b) | ((~d) & c);
            g = (uint32_t)((5 * i + 1) & 15);
        } else if (i < 48) {
            f = b ^ c ^ d;
            g = (uint32_t)((3 * i + 5) & 15);
        } else {
            f = c ^ (b | (~d));
            g = (uint32_t)((7 * i) & 15);
        }

        temp = d;
        d = c;
        c = b;
        b = b + MD5_LEFTROTATE(a + f + k[i] + w[g], r[i]);
        a = temp;
    }

    ctx->state[0] += a;
    ctx->state[1] += b;
    ctx->state[2] += c;
    ctx->state[3] += d;
}

static void md5_init(md5_ctx *ctx)
{
    ctx->state[0] = 0x67452301;
    ctx->state[1] = 0xefcdab89;
    ctx->state[2] = 0x98badcfe;
    ctx->state[3] = 0x10325476;
    ctx->bit_len = 0;
    ctx->buffer_len = 0;
}

static void md5_update(md5_ctx *ctx, const unsigned char *data, size_t len)
{
    size_t offset = 0;
    ctx->bit_len += (uint64_t)len * 8;

    if (ctx->buffer_len > 0) {
        size_t to_copy = 64 - ctx->buffer_len;
        if (to_copy > len) {
            to_copy = len;
        }
        memcpy(ctx->buffer + ctx->buffer_len, data, to_copy);
        ctx->buffer_len += to_copy;
        offset += to_copy;

        if (ctx->buffer_len == 64) {
            md5_transform(ctx, ctx->buffer);
            ctx->buffer_len = 0;
        }
    }

    while (offset + 64 <= len) {
        md5_transform(ctx, data + offset);
        offset += 64;
    }

    if (offset < len) {
        ctx->buffer_len = len - offset;
        memcpy(ctx->buffer, data + offset, ctx->buffer_len);
    }
}

static void md5_final(md5_ctx *ctx, unsigned char digest[16])
{
    uint64_t bit_len = ctx->bit_len;
    size_t i;

    ctx->buffer[ctx->buffer_len++] = 0x80;

    if (ctx->buffer_len > 56) {
        while (ctx->buffer_len < 64) {
            ctx->buffer[ctx->buffer_len++] = 0;
        }
        md5_transform(ctx, ctx->buffer);
        ctx->buffer_len = 0;
    }

    while (ctx->buffer_len < 56) {
        ctx->buffer[ctx->buffer_len++] = 0;
    }

    for (i = 0; i < 8; i++) {
        ctx->buffer[56 + i] = (unsigned char)((bit_len >> (8 * i)) & 0xff);
    }
    md5_transform(ctx, ctx->buffer);

    for (i = 0; i < 4; i++) {
        digest[i * 4] = (unsigned char)(ctx->state[i] & 0xff);
        digest[i * 4 + 1] = (unsigned char)((ctx->state[i] >> 8) & 0xff);
        digest[i * 4 + 2] = (unsigned char)((ctx->state[i] >> 16) & 0xff);
        digest[i * 4 + 3] = (unsigned char)((ctx->state[i] >> 24) & 0xff);
    }
}

static int md5_hex3(
    const char *first,
    size_t first_len,
    const char *second,
    size_t second_len,
    const char *third,
    size_t third_len,
    char **hash,
    size_t *hash_len
)
{
    static const char hex[] = "0123456789abcdef";
    md5_ctx ctx;
    unsigned char digest[16];
    char *out = (char *)malloc(33);
    size_t i;

    if (NULL == out) {
        return SQLCACHEID_ERROR_ALLOCATION;
    }

    md5_init(&ctx);
    md5_update(&ctx, (const unsigned char *)first, first_len);
    md5_update(&ctx, (const unsigned char *)second, second_len);
    md5_update(&ctx, (const unsigned char *)third, third_len);
    md5_final(&ctx, digest);

    for (i = 0; i < 16; i++) {
        out[i * 2] = hex[(digest[i] >> 4) & 0x0f];
        out[i * 2 + 1] = hex[digest[i] & 0x0f];
    }
    out[32] = '\0';

    *hash = out;
    *hash_len = 32;
    return SQLCACHEID_STATUS_OK;
}

const char *sqlcacheid_version(void)
{
    return "1.0.0";
}

void sqlcacheid_result_free(sqlcacheid_result *result)
{
    if (NULL == result) {
        return;
    }

    free(result->hash);
    free(result->cache_id);
    free(result->bind_json);
    memset(result, 0, sizeof(*result));
}

int sqlcacheid_provide(
    const char *session_id,
    size_t session_id_len,
    const char *select_sql,
    size_t select_sql_len,
    const char **bind_keys,
    const size_t *bind_key_lens,
    const char **bind_values,
    const size_t *bind_value_lens,
    size_t bind_count,
    sqlcacheid_result *out
)
{
    sbuf compatibility_replaced = {0};
    sbuf stripped = {0};
    sbuf zero_fixed = {0};
    sbuf one_fixed = {0};
    sbuf in_normalized = {0};
    sbuf bind_json = {0};
    int status;

    if (NULL == out) {
        return SQLCACHEID_ERROR_INVALID_ARGUMENT;
    }
    memset(out, 0, sizeof(*out));

    if (NULL == session_id || NULL == select_sql) {
        return SQLCACHEID_ERROR_INVALID_ARGUMENT;
    }
    if (bind_count > 0 && (NULL == bind_keys || NULL == bind_key_lens || NULL == bind_values || NULL == bind_value_lens)) {
        return SQLCACHEID_ERROR_INVALID_ARGUMENT;
    }

    status = lower_replace_compat(select_sql, select_sql_len, &compatibility_replaced);
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = replace_binary_cast_and_strip(
        compatibility_replaced.data,
        compatibility_replaced.len,
        &stripped
    );
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = replace_all_literal(stripped.data, stripped.len, "(0,0)", "(0)", &zero_fixed);
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = replace_all_literal(zero_fixed.data, zero_fixed.len, "(1,1)", "(1)", &one_fixed);
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = normalize_in_parts(one_fixed.data, one_fixed.len, &in_normalized);
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = build_bind_json(bind_keys, bind_key_lens, bind_values, bind_value_lens, bind_count, &bind_json);
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    status = md5_hex3(
        session_id,
        session_id_len,
        in_normalized.data,
        in_normalized.len,
        bind_json.data,
        bind_json.len,
        &out->hash,
        &out->hash_len
    );
    if (SQLCACHEID_STATUS_OK != status) {
        goto cleanup;
    }

    sbuf_detach(&in_normalized, &out->cache_id, &out->cache_id_len);
    sbuf_detach(&bind_json, &out->bind_json, &out->bind_json_len);
    out->status = SQLCACHEID_STATUS_OK;

cleanup:
    sbuf_free(&compatibility_replaced);
    sbuf_free(&stripped);
    sbuf_free(&zero_fixed);
    sbuf_free(&one_fixed);
    sbuf_free(&in_normalized);
    sbuf_free(&bind_json);

    if (SQLCACHEID_STATUS_OK != status) {
        sqlcacheid_result_free(out);
    }

    return status;
}
