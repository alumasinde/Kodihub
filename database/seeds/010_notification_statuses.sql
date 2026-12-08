INSERT IGNORE INTO notification_statuses (code, label, sort_order) VALUES
    ('queued',     'Queued',     10),
    ('sent',       'Sent',       20),
    ('delivered',  'Delivered',  30),
    ('read',       'Read',       35),
    ('failed',     'Failed',     40),
    ('fell_back',  'Fell back',  50),
    ('suppressed', 'Suppressed', 60);
