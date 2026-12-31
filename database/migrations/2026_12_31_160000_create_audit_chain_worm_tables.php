<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Journal d'audit chaîné SHA-256, isolé du schéma RLS (PR-01).
 * UPDATE / DELETE / TRUNCATE bloqués par trigger WORM, y compris pour le propriétaire.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS public.audit_chain_heads (
  tenant_id   uuid PRIMARY KEY,
  last_seq    bigint NOT NULL DEFAULT 0,
  last_hash   bytea NOT NULL DEFAULT decode(repeat('00', 32), 'hex')
);

CREATE TABLE IF NOT EXISTS public.audit_logs (
  tenant_id          uuid NOT NULL,
  seq                bigint NOT NULL,
  occurred_at        timestamptz NOT NULL,
  scope              text NOT NULL CHECK (scope IN ('auth', 'admin', 'complaint', 'ethics', 'export', 'security', 'platform')),
  actor_type         text NOT NULL CHECK (actor_type IN ('user', 'complainant', 'system', 'platform')),
  actor_id           uuid,
  action             text NOT NULL,
  target_type        text,
  target_id          uuid,
  payload            jsonb NOT NULL DEFAULT '{}'::jsonb,
  payload_canonical  text NOT NULL,
  payload_hash       bytea NOT NULL,
  prev_hash          bytea NOT NULL,
  entry_hash         bytea NOT NULL,
  PRIMARY KEY (tenant_id, seq)
);

CREATE INDEX IF NOT EXISTS audit_logs_target_idx ON public.audit_logs (tenant_id, target_type, target_id);

CREATE OR REPLACE FUNCTION public.audit_current_tenant_id() RETURNS uuid
  LANGUAGE sql STABLE PARALLEL SAFE AS
$$ SELECT NULLIF(current_setting('app.current_tenant_id', true), '')::uuid $$;

CREATE OR REPLACE FUNCTION public.audit_worm_block() RETURNS trigger
  LANGUAGE plpgsql AS
$$
BEGIN
  RAISE EXCEPTION 'worm_violation: % interdit sur %', TG_OP, TG_TABLE_NAME USING ERRCODE = '42501';
END $$;

CREATE OR REPLACE FUNCTION public.audit_logs_chain() RETURNS trigger
  LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public AS
$$
DECLARE
  v_head public.audit_chain_heads%ROWTYPE;
  v_ts   text;
BEGIN
  IF NEW.tenant_id IS NULL OR NEW.tenant_id IS DISTINCT FROM public.audit_current_tenant_id() THEN
    RAISE EXCEPTION 'audit_tenant_mismatch' USING ERRCODE = '42501';
  END IF;

  INSERT INTO public.audit_chain_heads (tenant_id) VALUES (NEW.tenant_id) ON CONFLICT DO NOTHING;
  SELECT * INTO v_head FROM public.audit_chain_heads WHERE tenant_id = NEW.tenant_id FOR UPDATE;

  NEW.seq               := v_head.last_seq + 1;
  NEW.occurred_at       := date_trunc('microseconds', clock_timestamp());
  NEW.payload_canonical := NEW.payload::text;
  NEW.payload_hash      := sha256(convert_to(NEW.payload_canonical, 'UTF8'));
  NEW.prev_hash         := v_head.last_hash;
  v_ts := to_char(NEW.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"');
  NEW.entry_hash := sha256(convert_to(
        encode(NEW.prev_hash, 'hex') || '|' || NEW.tenant_id::text || '|' || NEW.seq::text || '|' || v_ts
        || '|' || NEW.actor_type || ':' || COALESCE(NEW.actor_id::text, '-')
        || '|' || NEW.action || '|' || NEW.payload_canonical, 'UTF8'));

  UPDATE public.audit_chain_heads SET last_seq = NEW.seq, last_hash = NEW.entry_hash
   WHERE tenant_id = NEW.tenant_id;
  RETURN NEW;
END $$;

DROP TRIGGER IF EXISTS audit_logs_chain ON public.audit_logs;
CREATE TRIGGER audit_logs_chain BEFORE INSERT ON public.audit_logs
  FOR EACH ROW EXECUTE FUNCTION public.audit_logs_chain();

DROP TRIGGER IF EXISTS audit_logs_worm ON public.audit_logs;
CREATE TRIGGER audit_logs_worm BEFORE UPDATE OR DELETE ON public.audit_logs
  FOR EACH ROW EXECUTE FUNCTION public.audit_worm_block();

DROP TRIGGER IF EXISTS audit_logs_worm_truncate ON public.audit_logs;
CREATE TRIGGER audit_logs_worm_truncate BEFORE TRUNCATE ON public.audit_logs
  FOR EACH STATEMENT EXECUTE FUNCTION public.audit_worm_block();

DROP TRIGGER IF EXISTS audit_chain_heads_worm ON public.audit_chain_heads;
CREATE TRIGGER audit_chain_heads_worm BEFORE DELETE ON public.audit_chain_heads
  FOR EACH ROW EXECUTE FUNCTION public.audit_worm_block();

CREATE OR REPLACE FUNCTION public.audit_verify_chain(
  p_tenant uuid,
  p_from_seq bigint DEFAULT 1,
  p_to_seq bigint DEFAULT NULL
) RETURNS TABLE (ok boolean, checked bigint, first_broken_seq bigint)
  LANGUAGE plpgsql STABLE AS
$$
DECLARE
  r        record;
  v_prev   bytea;
  v_calc   bytea;
  v_n      bigint := 0;
BEGIN
  IF p_from_seq <= 1 THEN
    v_prev := decode(repeat('00', 32), 'hex');
  ELSE
    SELECT a.entry_hash INTO v_prev FROM public.audit_logs a
     WHERE a.tenant_id = p_tenant AND a.seq = p_from_seq - 1;
  END IF;

  FOR r IN SELECT * FROM public.audit_logs a
            WHERE a.tenant_id = p_tenant
              AND a.seq >= GREATEST(p_from_seq, 1)
              AND (p_to_seq IS NULL OR a.seq <= p_to_seq)
            ORDER BY a.seq LOOP
    v_calc := sha256(convert_to(
        encode(v_prev, 'hex') || '|' || r.tenant_id::text || '|' || r.seq::text || '|'
        || to_char(r.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
        || '|' || r.actor_type || ':' || COALESCE(r.actor_id::text, '-')
        || '|' || r.action || '|' || r.payload_canonical, 'UTF8'));
    IF r.prev_hash IS DISTINCT FROM v_prev OR r.entry_hash IS DISTINCT FROM v_calc
       OR r.payload_hash IS DISTINCT FROM sha256(convert_to(r.payload_canonical, 'UTF8')) THEN
      RETURN QUERY SELECT false, v_n, r.seq; RETURN;
    END IF;
    v_prev := r.entry_hash; v_n := v_n + 1;
  END LOOP;

  RETURN QUERY SELECT true, v_n, NULL::bigint;
END $$;

ALTER TABLE public.audit_logs ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.audit_logs FORCE ROW LEVEL SECURITY;
ALTER TABLE public.audit_chain_heads ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.audit_chain_heads FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS audit_logs_tenant ON public.audit_logs;
CREATE POLICY audit_logs_tenant ON public.audit_logs
  USING (tenant_id = public.audit_current_tenant_id())
  WITH CHECK (tenant_id = public.audit_current_tenant_id());

DROP POLICY IF EXISTS audit_heads_tenant ON public.audit_chain_heads;
CREATE POLICY audit_heads_tenant ON public.audit_chain_heads
  USING (tenant_id = public.audit_current_tenant_id())
  WITH CHECK (tenant_id = public.audit_current_tenant_id());

REVOKE ALL ON public.audit_logs, public.audit_chain_heads FROM PUBLIC;
REVOKE UPDATE, DELETE, TRUNCATE ON public.audit_logs FROM PUBLIC;

DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_user') THEN
    GRANT SELECT, INSERT ON public.audit_logs TO app_user;
    GRANT SELECT ON public.audit_chain_heads TO app_user;
    GRANT EXECUTE ON FUNCTION public.audit_verify_chain(uuid, bigint, bigint) TO app_user;
    GRANT EXECUTE ON FUNCTION public.audit_current_tenant_id() TO app_user;
    REVOKE UPDATE, DELETE, TRUNCATE ON public.audit_logs FROM app_user;
    REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON public.audit_chain_heads FROM app_user;
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_worker') THEN
    GRANT SELECT, INSERT ON public.audit_logs TO app_worker;
    GRANT SELECT ON public.audit_chain_heads TO app_worker;
    GRANT EXECUTE ON FUNCTION public.audit_verify_chain(uuid, bigint, bigint) TO app_worker;
    REVOKE UPDATE, DELETE, TRUNCATE ON public.audit_logs FROM app_worker;
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_owner') THEN
    GRANT EXECUTE ON FUNCTION public.audit_verify_chain(uuid, bigint, bigint) TO app_owner;
  END IF;
END $$;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS audit_logs_chain ON public.audit_logs;
DROP TRIGGER IF EXISTS audit_logs_worm ON public.audit_logs;
DROP TRIGGER IF EXISTS audit_logs_worm_truncate ON public.audit_logs;
DROP TRIGGER IF EXISTS audit_chain_heads_worm ON public.audit_chain_heads;
DROP FUNCTION IF EXISTS public.audit_verify_chain(uuid, bigint, bigint);
DROP FUNCTION IF EXISTS public.audit_logs_chain();
DROP FUNCTION IF EXISTS public.audit_worm_block();
DROP FUNCTION IF EXISTS public.audit_current_tenant_id();
DROP TABLE IF EXISTS public.audit_logs;
DROP TABLE IF EXISTS public.audit_chain_heads;
SQL);
    }
};
