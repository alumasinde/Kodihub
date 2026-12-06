INSERT IGNORE INTO upload_statuses (code, label, sort_order) VALUES
    ('pending',    'Waiting for file', 10),
    ('uploaded',   'Uploaded',         20),
    ('processing', 'Processing',       30),
    ('ready',      'Ready',            40),
    ('failed',     'Rejected',         50);
