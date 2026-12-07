<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 扩展 model_connection_profiles 与 model_slot_bindings 的 slot 约束，
 * 支持 text / vision / embedding / image 四个多能力模型用途，
 * 保留全部既有数据、唯一索引与复合外键 model_binding_profile_identity。
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE model_slot_bindings DROP CONSTRAINT IF EXISTS model_slot_bindings_slot_check');
            DB::statement('ALTER TABLE model_connection_profiles DROP CONSTRAINT IF EXISTS model_connection_profiles_slot_check');
            DB::statement("ALTER TABLE model_connection_profiles ADD CONSTRAINT model_connection_profiles_slot_check CHECK (slot IN ('text', 'vision', 'embedding', 'image'))");
            DB::statement("ALTER TABLE model_slot_bindings ADD CONSTRAINT model_slot_bindings_slot_check CHECK (slot IN ('text', 'vision', 'embedding', 'image'))");

            return;
        }

        if ($driver === 'sqlite') {
            $profiles = DB::table('model_connection_profiles')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
            $bindings = DB::table('model_slot_bindings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

            Schema::disableForeignKeyConstraints();
            try {
                Schema::drop('model_slot_bindings');
                Schema::drop('model_connection_profiles');

                Schema::create('model_connection_profiles', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                    $table->string('slot', 32);
                    $table->string('provider', 32);
                    $table->string('label', 100)->nullable();
                    $table->string('target_alias', 100);
                    $table->string('target_revision', 64);
                    $table->string('base_url', 2048);
                    $table->string('model', 512)->nullable();
                    $table->string('auth_mode', 32);
                    $table->text('credential')->nullable();
                    $table->json('options')->nullable();
                    $table->unsignedBigInteger('revision')->default(1);
                    $table->boolean('enabled')->default(true);
                    $table->timestamps();
                    $table->unique(['tenant_id', 'slot']);
                    $table->unique(['id', 'tenant_id', 'slot'], 'model_profiles_binding_identity');
                });

                Schema::create('model_slot_bindings', function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                    $table->string('slot', 32);
                    $table->string('source_type', 32);
                    $table->unsignedBigInteger('profile_id')->nullable();
                    $table->timestamps();
                    $table->unique(['tenant_id', 'slot']);
                    $table->foreign(['profile_id', 'tenant_id', 'slot'], 'model_binding_profile_identity')
                        ->references(['id', 'tenant_id', 'slot'])->on('model_connection_profiles');
                });

                if ($profiles !== []) {
                    DB::table('model_connection_profiles')->insert($profiles);
                }
                if ($bindings !== []) {
                    DB::table('model_slot_bindings')->insert($bindings);
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }

            return;
        }

        // MySQL / MariaDB fallback
        Schema::table('model_connection_profiles', function (Blueprint $table) {
            $table->string('slot', 32)->change();
        });
        Schema::table('model_slot_bindings', function (Blueprint $table) {
            $table->string('slot', 32)->change();
        });
    }

    public function down(): void
    {
        // Widen-only migration: existing embedding/image rows must not be truncated on rollback.
    }
};
