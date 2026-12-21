#!/usr/bin/env bash

configure_magento_composer_auth() {
    : "${MAGENTO_PUBLIC_KEY:?Set MAGENTO_PUBLIC_KEY for Magento Composer authentication}"
    : "${MAGENTO_PRIVATE_KEY:?Set MAGENTO_PRIVATE_KEY for Magento Composer authentication}"

    export COMPOSER_AUTH
    COMPOSER_AUTH=$(python3 - <<'PY_COMPOSER_AUTH'
import json
import os

auth = {
    "http-basic": {
        "repo.magento.com": {
            "username": os.environ["MAGENTO_PUBLIC_KEY"],
            "password": os.environ["MAGENTO_PRIVATE_KEY"],
        }
    }
}
print(json.dumps(auth, separators=(",", ":")))
PY_COMPOSER_AUTH
    )
}
