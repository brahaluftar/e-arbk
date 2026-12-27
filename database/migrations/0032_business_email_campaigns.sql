SET XACT_ABORT ON;
GO

-- Email campaigns to businesses (first: New Year 2027 greeting). One recipient row per unique e-mail address;
-- the link in the e-mail confirms the address, opens the self-declaration and the SSO registration.
-- Sending is started by an administrator, sector by sector (NACE), within a daily limit.
CREATE TABLE dbo.email_campaigns (
    id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_email_campaigns PRIMARY KEY,
    code varchar(40) NOT NULL CONSTRAINT UQ_email_campaigns_code UNIQUE,
    name nvarchar(200) NOT NULL,
    subject nvarchar(300) NOT NULL,
    status_code varchar(20) NOT NULL CONSTRAINT DF_email_campaigns_status DEFAULT 'PAUSED',
    daily_limit int NOT NULL CONSTRAINT DF_email_campaigns_daily DEFAULT 4000,
    per_minute int NOT NULL CONSTRAINT DF_email_campaigns_minute DEFAULT 15,
    window_start_hour tinyint NOT NULL CONSTRAINT DF_email_campaigns_wstart DEFAULT 8,
    window_end_hour tinyint NOT NULL CONSTRAINT DF_email_campaigns_wend DEFAULT 17,
    send_dates nvarchar(400) NULL,
    send_weekdays_from date NULL,
    bounce_stop_percent decimal(5,2) NOT NULL CONSTRAINT DF_email_campaigns_bounce DEFAULT 5.00,
    link_days int NOT NULL CONSTRAINT DF_email_campaigns_link DEFAULT 60,
    paused_reason nvarchar(400) NULL,
    created_by_user_id bigint NOT NULL,
    created_at datetime2(3) NOT NULL CONSTRAINT DF_email_campaigns_created DEFAULT SYSUTCDATETIME(),
    CONSTRAINT CK_email_campaigns_status CHECK (status_code IN ('RUNNING','PAUSED','DONE')),
    CONSTRAINT CK_email_campaigns_limits CHECK (daily_limit BETWEEN 1 AND 9000 AND per_minute BETWEEN 1 AND 30 AND window_start_hour < window_end_hour AND window_end_hour <= 24),
    CONSTRAINT FK_email_campaigns_creator FOREIGN KEY(created_by_user_id) REFERENCES dbo.app_users(id)
);
GO

CREATE TABLE dbo.email_campaign_recipients (
    id bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_email_campaign_recipients PRIMARY KEY,
    campaign_id int NOT NULL,
    email nvarchar(254) NOT NULL,
    normalized_email nvarchar(254) NOT NULL,
    sector nvarchar(200) NOT NULL,
    is_pilot bit NOT NULL CONSTRAINT DF_ecr_pilot DEFAULT 0,
    status_code varchar(20) NOT NULL CONSTRAINT DF_ecr_status DEFAULT 'NEW',
    queued_at datetime2(3) NULL,
    queued_by_user_id bigint NULL,
    token_hash binary(32) NULL,
    marker varchar(40) NULL,
    attempts tinyint NOT NULL CONSTRAINT DF_ecr_attempts DEFAULT 0,
    sent_at datetime2(3) NULL,
    failure_message nvarchar(600) NULL,
    bounced_at datetime2(3) NULL,
    bounce_code varchar(20) NULL,
    opened_at datetime2(3) NULL,
    confirmed_at datetime2(3) NULL,
    declared_at datetime2(3) NULL,
    registered_at datetime2(3) NULL,
    not_mine_at datetime2(3) NULL,
    unsubscribed_at datetime2(3) NULL,
    CONSTRAINT UQ_ecr_campaign_email UNIQUE(campaign_id, normalized_email),
    CONSTRAINT CK_ecr_status CHECK (status_code IN ('NEW','QUEUED','SENT','FAILED','BOUNCED_SOFT','BOUNCED_HARD','SKIPPED')),
    CONSTRAINT FK_ecr_campaign FOREIGN KEY(campaign_id) REFERENCES dbo.email_campaigns(id)
);
CREATE INDEX IX_ecr_queue ON dbo.email_campaign_recipients(campaign_id, status_code, queued_at, id);
CREATE UNIQUE INDEX UQ_ecr_token ON dbo.email_campaign_recipients(token_hash) WHERE token_hash IS NOT NULL;
CREATE UNIQUE INDEX UQ_ecr_marker ON dbo.email_campaign_recipients(marker) WHERE marker IS NOT NULL;
CREATE INDEX IX_ecr_sent ON dbo.email_campaign_recipients(campaign_id, sent_at);
GO

CREATE TABLE dbo.email_campaign_recipient_businesses (
    recipient_id bigint NOT NULL,
    business_id int NOT NULL,
    CONSTRAINT PK_ecrb PRIMARY KEY(recipient_id, business_id),
    CONSTRAINT FK_ecrb_recipient FOREIGN KEY(recipient_id) REFERENCES dbo.email_campaign_recipients(id)
);
GO

-- What is known about an address, across campaigns (VERIFIED by a click, INVALID after a permanent bounce).
CREATE TABLE dbo.email_address_status (
    normalized_email nvarchar(254) NOT NULL CONSTRAINT PK_email_address_status PRIMARY KEY,
    status_code varchar(20) NOT NULL,
    verified_at datetime2(3) NULL,
    invalid_at datetime2(3) NULL,
    invalid_reason nvarchar(300) NULL,
    unsubscribed_at datetime2(3) NULL,
    updated_at datetime2(3) NOT NULL CONSTRAINT DF_email_address_status_updated DEFAULT SYSUTCDATETIME(),
    CONSTRAINT CK_email_address_status CHECK (status_code IN ('VERIFIED','INVALID','UNSUBSCRIBED','NOT_OWNER'))
);
GO

-- Bounce messages already read from the bounce mailbox (Graph message id), so each is handled once.
CREATE TABLE dbo.email_campaign_bounce_messages (
    graph_message_id nvarchar(300) NOT NULL CONSTRAINT PK_ecbm PRIMARY KEY,
    recipient_id bigint NULL,
    result_code varchar(20) NOT NULL,
    processed_at datetime2(3) NOT NULL CONSTRAINT DF_ecbm_processed DEFAULT SYSUTCDATETIME()
);
GO

-- Self-declaration from the campaign link: proposed changes, applied only after an official approves them.
CREATE TABLE dbo.business_self_declarations (
    id bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_business_self_declarations PRIMARY KEY,
    business_id int NOT NULL,
    recipient_id bigint NULL,
    address nvarchar(300) NULL,
    phone_number nvarchar(50) NULL,
    email nvarchar(254) NULL,
    contact_person nvarchar(200) NULL,
    units_count int NULL,
    note nvarchar(1000) NULL,
    status_code varchar(20) NOT NULL CONSTRAINT DF_bsd_status DEFAULT 'PENDING',
    submitted_at datetime2(3) NOT NULL CONSTRAINT DF_bsd_submitted DEFAULT SYSUTCDATETIME(),
    ip_hash binary(32) NULL,
    reviewed_by_user_id bigint NULL,
    reviewed_at datetime2(3) NULL,
    review_note nvarchar(500) NULL,
    CONSTRAINT CK_bsd_status CHECK (status_code IN ('PENDING','APPROVED','REJECTED')),
    CONSTRAINT CK_bsd_units CHECK (units_count IS NULL OR units_count BETWEEN 0 AND 1000)
);
CREATE INDEX IX_bsd_status ON dbo.business_self_declarations(status_code, submitted_at);
GO
