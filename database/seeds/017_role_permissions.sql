-- caretaker/owner/agent can create listings; field_agent verifies and manages
-- buildings; moderator moderates and resolves; editor writes area guides and
-- landmarks; admin gets everything.
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p
    ON p.code = 'listing.create'
    WHERE r.code IN ('caretaker', 'owner', 'agent', 'field_agent', 'moderator', 'admin');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p
    ON p.code IN ('listing.verify', 'building.manage')
    WHERE r.code IN ('field_agent', 'admin');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p
    ON p.code IN ('listing.moderate', 'report.resolve')
    WHERE r.code IN ('moderator', 'admin');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p
    ON p.code IN ('admin.access', 'user.manage')
    WHERE r.code = 'admin';
INSERT IGNORE INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p
    ON p.code = 'content.manage'
    WHERE r.code IN ('editor', 'admin');
