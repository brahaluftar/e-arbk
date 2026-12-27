<?php
declare(strict_types=1);

return [
    'APP_ENV' => 'development',
    'APP_DEBUG' => 'false',
    'APP_URL' => 'http://localhost/arbk',
    'APP_TIMEZONE' => 'Europe/Belgrade',
    'APP_SESSION_NAME' => 'arbk_admin',
    'APP_KEY' => '',
    'GRAPH_TENANT_ID' => '',
    'GRAPH_CLIENT_ID' => '',
    'GRAPH_CLIENT_SECRET' => '',
    'GRAPH_SENDER_MAILBOX' => 'no-reply@kryeqyteti.net',
    'GRAPH_BASE_URL' => 'https://graph.microsoft.com/v1.0',
    'GRAPH_TIMEOUT_SECONDS' => '15',
    'PASSWORD_RESET_TTL_SECONDS' => '1800',
    'FORCE_HTTPS' => 'false',
    'TRUST_PROXY_HEADERS' => 'false',
    // Both workstations use their own local SQL2025 instance.
    'DB_HOST' => 'localhost\\sql2025',
    'DB_NAME' => 'ARBK',
    'DB_USER' => '',
    'DB_PASSWORD' => '',
    'DB_TRUSTED_CONNECTION' => 'true',
    'DB_ENCRYPT' => 'false',
    'DB_TRUST_SERVER_CERTIFICATE' => 'true',
    'PAGE_SIZE' => '25',
    'CSRF_TTL_SECONDS' => '7200',
    'LOGIN_RATE_WINDOW_SECONDS' => '900',
    'LOGIN_RATE_MAX_ATTEMPTS' => '5',
    'LOGIN_RATE_BLOCK_SECONDS' => '900',
    'BACKUP_MODE' => 'managed',
    'DB_BACKUP_PATH' => '',
    'IMPORT_MAX_BYTES' => '157286400',
    'INVOICE_DUE_DAYS' => '30',
    'ANNUAL_INVOICE_BATCH_SIZE' => '200',
    // Which tariff sources the annual invoice job and the income estimate use (see BillingPolicy).
    'BILLING_TARIFF_SOURCES' => 'DISCOUNT,REGISTERED',
    'MUNICIPALITY_NAME' => 'KOMUNA E PRISHTINËS',
    // Optional translations for English / Serbian invoices; built-in texts are used when empty.
    'MUNICIPALITY_NAME_EN' => '',
    'MUNICIPALITY_NAME_SR' => '',
    'INVOICE_LEGAL_TEXT_EN' => '',
    'INVOICE_LEGAL_TEXT_SR' => '',
    'MUNICIPALITY_ADDRESS' => '',
    'MUNICIPALITY_CONTACT' => '',
    'MUNICIPAL_BANK_ACCOUNT' => '',
    // Invoice texts (see docs/invoice-texts.md). Empty = the built-in text of InvoiceTranslations; each key also
    // accepts _EN and _SR variants for English and Serbian invoices.
    'INVOICE_ISSUER' => '',
    'INVOICE_TAX_LABEL' => '',
    'INVOICE_TAX_LABEL_PROFESSIONAL' => '',
    // NACE codes (or their first digits) billed as professional services; empty = one label for every business.
    'INVOICE_PROFESSIONAL_NACE' => '69,70,71,72,73,74,75',
    'INVOICE_LEGAL_BASIS' => '',
    'INVOICE_PAYMENT_TERMS' => '',
    'INVOICE_WARNING' => '',
    'INVOICE_LEGAL_TEXT' => '',
    // Email campaigns: sender (empty = GRAPH_SENDER_MAILBOX) and the mailbox the app reads bounces from (needs Graph Mail.Read).
    'CAMPAIGN_SENDER_MAILBOX' => '',
    'CAMPAIGN_BOUNCE_MAILBOX' => '',
];
