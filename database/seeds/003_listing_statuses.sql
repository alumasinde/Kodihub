INSERT IGNORE INTO listing_statuses (code, label, sort_order) VALUES
    ('draft',          'Draft',           10),
    ('pending_review', 'Pending review',  20),
    ('active',         'Active',          30),
    ('disputed',       'Disputed',        40),
    ('taken',          'Taken',           50),
    ('archived',       'Archived',        60),
    ('rejected',       'Rejected',        70);
