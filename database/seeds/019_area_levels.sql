-- Labels are updated on re-seed: "town" covers towns and Nairobi areas (Westlands, Kasarani).
INSERT INTO area_levels (code, label, sort_order) VALUES
    ('county', 'County',      10),
    ('town',   'Town / area', 20),
    ('estate', 'Estate',      30)
ON DUPLICATE KEY UPDATE label = VALUES(label), sort_order = VALUES(sort_order);
