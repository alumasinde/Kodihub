-- Launch areas (design §15). Centres are approximate: confirm on the ground before
-- the pin check is enforced. Estates are added from admin (M17), not here.
-- INSERT ... SELECT so a parent can be read from the same table on both engines.
INSERT IGNORE INTO areas (parent_id, area_level_id, slug, name, sort_order, created_at)
SELECT NULL, l.id, v.slug, v.name, v.sort_order, UTC_TIMESTAMP()
FROM area_levels l
JOIN (SELECT 'kiambu' AS slug, 'Kiambu' AS name, 10 AS sort_order
      UNION ALL SELECT 'nairobi', 'Nairobi', 20) v
WHERE l.code = 'county';

INSERT IGNORE INTO areas (parent_id, area_level_id, slug, name, centre_lat, centre_lng, radius_m, sort_order, created_at)
SELECT p.id, l.id, v.slug, v.name, v.lat, v.lng, v.radius_m, v.sort_order, UTC_TIMESTAMP()
FROM (SELECT 'kiambu' AS parent, 'ruaka' AS slug, 'Ruaka' AS name, -1.2068000 AS lat, 36.7787000 AS lng, 2500 AS radius_m, 10 AS sort_order
      UNION ALL SELECT 'nairobi', 'rosslyn',    'Rosslyn',    -1.2245000, 36.8010000, 2000, 20
      UNION ALL SELECT 'nairobi', 'two-rivers', 'Two Rivers', -1.2105000, 36.7950000, 1500, 30) v
JOIN areas p ON p.slug = v.parent
JOIN area_levels l ON l.code = 'town';
