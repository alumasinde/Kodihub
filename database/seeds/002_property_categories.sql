-- kind_id resolved from property_kinds.code.
INSERT IGNORE INTO property_categories (kind_id, code, label, sort_order) VALUES
    ((SELECT id FROM property_kinds WHERE code = 'house'), 'bedsitter', 'Bedsitter',   10),
    ((SELECT id FROM property_kinds WHERE code = 'house'), 'studio',    'Studio',      20),
    ((SELECT id FROM property_kinds WHERE code = 'house'), '1br',      '1 Bedroom',    30),
    ((SELECT id FROM property_kinds WHERE code = 'house'), '2br',      '2 Bedroom',    40),
    ((SELECT id FROM property_kinds WHERE code = 'house'), '3br',      '3 Bedroom',    50),
    ((SELECT id FROM property_kinds WHERE code = 'shop'),  'shop',     'Shop',         60),
    ((SELECT id FROM property_kinds WHERE code = 'shop'),  'stall',    'Stall',        70),
    ((SELECT id FROM property_kinds WHERE code = 'shop'),  'office',   'Office',       80),
    ((SELECT id FROM property_kinds WHERE code = 'shop'),  'godown',   'Godown',       90);
