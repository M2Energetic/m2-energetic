#define FFI_SCOPE "PCODE_M2ENERGETIC_SQLCACHEID"
// #define FFI_LIB "./libsqlcacheid.so"
#define FFI_LIB "/var/www/html/vendor/pcode/m2-energetic/libsqlcacheid/libsqlcacheid.so"

enum {
    SQLCACHEID_STATUS_OK = 0,
    SQLCACHEID_ERROR_ALLOCATION = -1,
    SQLCACHEID_ERROR_INVALID_UTF8 = -2,
    SQLCACHEID_ERROR_INVALID_ARGUMENT = -3
};

typedef struct sqlcacheid_result {
    int status;
    char *hash;
    unsigned long hash_len;
    char *cache_id;
    unsigned long cache_id_len;
    char *bind_json;
    unsigned long bind_json_len;
} sqlcacheid_result;

int sqlcacheid_provide(
    const char *session_id,
    unsigned long session_id_len,
    const char *select_sql,
    unsigned long select_sql_len,
    const char **bind_keys,
    const unsigned long *bind_key_lens,
    const char **bind_values,
    const unsigned long *bind_value_lens,
    unsigned long bind_count,
    sqlcacheid_result *out
);

void sqlcacheid_result_free(sqlcacheid_result *result);

const char *sqlcacheid_version(void);
