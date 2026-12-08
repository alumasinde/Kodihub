-- Meta's review state of a WhatsApp template (design §18). Only 'approved' is sent.
INSERT IGNORE INTO provider_template_statuses (code, label, sort_order) VALUES
    ('approved', 'Approved',       10),
    ('pending',  'Pending review', 20),
    ('rejected', 'Rejected',       30),
    ('paused',   'Paused',         40),
    ('disabled', 'Disabled',       50),
    ('unknown',  'Unknown',        60);
