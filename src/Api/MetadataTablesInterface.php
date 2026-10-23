<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface MetadataTablesInterface
{
    public const TABLES_COLUMNS = [
        # Websites, store groups, store views
        'store_website' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'store_group' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'store' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Theme/design
        'theme' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'design_change' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'layout_link' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # EAV structure
        'eav_entity_type' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute_set' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute_group' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_entity_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute_label' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute_option' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute_option_value' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_form_type' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_form_fieldset' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_form_element' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Customer attribute metadata
        'customer_eav_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'customer_form_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'customer_group' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Catalog metadata
        'catalog_product_link_type' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'catalog_product_link_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Stock metadata
        'cataloginventory_stock' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'inventory_stock' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'inventory_stock_sales_channel' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'inventory_source_stock_link' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'inventory_source_carrier_link' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Directory/reference data
        'directory_country' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'directory_country_format' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'directory_country_region' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'directory_country_region_name' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'directory_currency_rate' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Tax metadata
        'tax_class' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'tax_calculation_rule' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'tax_calculation_rate' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'tax_calculation_rate_title' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'tax_calculation' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Shipping configuration
        'shipping_tablerate' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Order status metadata
        'sales_order_status' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'sales_order_status_state' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Sequence configuration
        'sales_sequence_meta' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'sales_sequence_profile' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Rating/review dictionaries
        'rating_entity' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'rating' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'rating_option' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'rating_store' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'rating_title' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'review_entity' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'review_status' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],

        # Other tables
        'catalog_eav_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
        'eav_attribute' => [
            'include_columns' => null,
            'exclude_columns' => [],
        ],
    ];

    /**
     * @see https://github.com/elgentos/gdpr-dump-magento-2-extensions/blob/main/gdpr-dump.yaml
     * @see https://github.com/Smile-SA/gdpr-dump/blob/5.x/app/config/templates/magento2.yaml
     * TODO: add more tables
     */
    public const TABLES_EXCLUDE = [
        'admin_activity',
        'admin_activity_login_log',
        'admin_passwords',
        'admin_user',
        'admin_user_session',
        'am_customform_answer',
        'amasty_acart_blacklist',
        'amasty_acart_history',
        'amasty_acart_rule_quote',
        'amasty_amrma_request',
        'amasty_blog_comments',
        'amasty_gdpr_consent_log',
        'amasty_groupcat_request',
        'amasty_hideprice_request',
        'aw_followup_queue',
        'aw_pq_email_queue',
        'aw_pq_notification_subscriber',
        'aw_pq_question',
        'bss_product_alert_stock',
        'cache',
        'cache_tag',
        'catgento_activity',
        'catgento_login_activity',
        'company',
        'company_advanced_customer_entity',
        'company_credit_history',
        'company_order_entity',
        'customer_address_entity',
        'customer_entity',
        'customer_grid_flat',
        'customer_visitor',
        'eav_attribute_option', # added
        'eav_attribute_option_value', # added
        'email_abandoned_cart',
        'email_automation',
        'email_campaign',
        'email_contact',
        'email_sms_order_queue',
        'infomodus_caship',
        'integration',
        'kiwicommerce_activity',
        'kiwicommerce_customer_password_log',
        'kiwicommerce_email_log',
        'kiwicommerce_login_activity',
        'kiwicommerce_login_as_customer',
        'magento_giftregistry_entity',
        'magento_giftregistry_person',
        'magento_invitation',
        'magento_logging_event',
        'magento_logging_event_changes',
        'magento_login_as_customer_log',
        'magento_rma',
        'magento_rma_shipping_label',
        'magento_rma_status_history',
        'magento_sales_creditmemo_grid_archive',
        'magento_sales_invoice_grid_archive',
        'magento_sales_order_grid_archive',
        'magento_sales_shipment_grid_archive',
        'mageplaza_blog_comment',
        'mageplaza_company_accounts_company',
        'mageplaza_smtp_log',
        'mega_productinquery_query_log',
        'negotiable_quote_comment',
        'negotiable_quote_grid',
        'newsletter_queue',
        'newsletter_subscriber',
        'password_reset_request_event',
        'persistent_session',
        'quote',
        'quote_address',
        'quote_payment',
        'rating_option_vote',
        'report_event',
        'review_detail',
        'sales_creditmemo',
        'sales_creditmemo_comment',
        'sales_creditmemo_grid',
        'sales_invoice',
        'sales_invoice_comment',
        'sales_invoice_grid',
        'sales_order',
        'sales_order_address',
        'sales_order_grid',
        'sales_order_payment',
        'sales_shipment',
        'sales_shipment_comment',
        'sales_shipment_grid',
        'sales_shipment_track',
        'session',
        'vat_validation',
    ];
}
