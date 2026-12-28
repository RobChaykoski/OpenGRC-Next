<?php

use App\Enums\ApplicationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A discovered application has no owner or vendor until a person assigns
        // them. Keeping the foreign keys nullable is what lets discovery propose
        // a row without inventing an owner.
        Schema::table('applications', function (Blueprint $table) {
            $table->foreignId('owner_id')->nullable()->change();
            $table->foreignId('vendor_id')->nullable()->change();

            $table->string('source', 32)->nullable()->after('name');
            $table->string('external_key', 191)->nullable()->after('source');
            $table->timestamp('discovered_at')->nullable()->after('status');
            $table->timestamp('last_seen_at')->nullable()->after('discovered_at');

            $table->unique(['source', 'external_key']);
        });

        $this->widenStatusEnum();

        Schema::create('application_asset', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained('applications')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['application_id', 'asset_id']);
        });

        Schema::table('model_artifacts', function (Blueprint $table) {
            $table->string('external_key', 191)->nullable()->after('name');
            $table->index(['asset_id', 'external_key']);
        });
    }

    public function down(): void
    {
        Schema::table('model_artifacts', function (Blueprint $table) {
            $table->dropIndex(['asset_id', 'external_key']);
            $table->dropColumn('external_key');
        });

        Schema::dropIfExists('application_asset');

        Schema::table('applications', function (Blueprint $table) {
            $table->dropUnique(['source', 'external_key']);
            $table->dropColumn(['source', 'external_key', 'discovered_at', 'last_seen_at']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE applications MODIFY status ENUM('Approved','Rejected','Limited','Expired') NOT NULL DEFAULT 'Approved'");
        } elseif (DB::getDriverName() === 'pgsql') {
            $this->setPostgresStatusConstraint(['Approved', 'Rejected', 'Limited', 'Expired']);
        } else {
            Schema::table('applications', function (Blueprint $table) {
                $table->enum('status', ['Approved', 'Rejected', 'Limited', 'Expired'])
                    ->default('Approved')
                    ->change();
            });
        }

        Schema::table('applications', function (Blueprint $table) {
            $table->foreignId('owner_id')->nullable(false)->change();
            $table->foreignId('vendor_id')->nullable(false)->change();
        });
    }

    private function widenStatusEnum(): void
    {
        $values = array_column(ApplicationStatus::cases(), 'value');

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE applications MODIFY status ENUM('Approved','Rejected','Limited','Expired','Discovered') NOT NULL DEFAULT 'Approved'");

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            // Laravel's change() emits an inline CHECK in ALTER COLUMN TYPE,
            // which PostgreSQL rejects. The initial enum created a named
            // applications_status_check constraint, so replace it directly.
            $this->setPostgresStatusConstraint($values);

            return;
        }

        Schema::table('applications', function (Blueprint $table) use ($values) {
            $table->enum('status', $values)
                ->default(ApplicationStatus::APPROVED->value)
                ->change();
        });
    }

    /**
     * @param  array<int, string>  $values
     */
    private function setPostgresStatusConstraint(array $values): void
    {
        $quoted = implode(',', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $values,
        ));

        DB::statement('ALTER TABLE applications DROP CONSTRAINT IF EXISTS applications_status_check');
        DB::statement("ALTER TABLE applications ADD CONSTRAINT applications_status_check CHECK (status IN ({$quoted}))");
    }
};
