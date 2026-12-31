<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Applique database/sql/001_schema_rls.sql avec le rôle app_owner.
 * Le provisionnement des rôles reste à la charge de l'init Docker / du superutilisateur.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $owner = DB::connection('pgsql_owner');

        $roles = $owner->select(
            "SELECT rolname FROM pg_roles WHERE rolname IN ('app_owner', 'app_user', 'app_runtime', 'app_platform', 'app_security_definer')"
        );

        if (count($roles) < 5) {
            throw new RuntimeException(
                'Les rôles PostgreSQL du socle sont absents. Exécuter database/init/10-apply.sh ou le bloc de provisionnement de 001_schema_rls.sql.'
            );
        }

        $exists = $owner->selectOne("SELECT to_regclass('app.tenants') AS tenants");
        if ($exists && $exists->tenants) {
            return;
        }

        $sql = file_get_contents(database_path('sql/001_schema_rls.sql'));
        if ($sql === false) {
            throw new RuntimeException('Impossible de lire database/sql/001_schema_rls.sql');
        }

        $marker = "\nBEGIN;\n";
        $pos = strpos($sql, $marker);
        if ($pos === false) {
            throw new RuntimeException('Marqueur BEGIN; introuvable dans 001_schema_rls.sql');
        }

        $owner->unprepared(substr($sql, $pos + 1));
    }

    public function down(): void
    {
        // Le schéma métier n'est pas détruit automatiquement : RLS, WORM et données tenant.
    }
};
