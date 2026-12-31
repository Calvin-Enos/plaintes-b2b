-- Résolution du tenant par slug avant que le contexte RLS soit posé.
-- Le slug est déjà public (URL /p/{slug}). La fonction ne renvoie que l'uuid.

CREATE OR REPLACE FUNCTION app.lookup_tenant_id(p_slug text)
RETURNS uuid
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, app
AS $$
  SELECT t.id
    FROM app.tenants t
   WHERE t.slug = lower(p_slug)
     AND t.status = 'active'
   LIMIT 1;
$$;

ALTER FUNCTION app.lookup_tenant_id(text) OWNER TO app_security_definer;
REVOKE EXECUTE ON FUNCTION app.lookup_tenant_id(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION app.lookup_tenant_id(text) TO app_user, app_runtime;
