<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::dropIfExists('site_module_depobj');

        if (Schema::hasColumn('site_modules', 'enable_sharedparams')) {
            Schema::table('site_modules', function (Blueprint $table) {
                $table->dropColumn('enable_sharedparams');
            });
        }

        if (Schema::hasColumn('site_modules', 'guid')) {
            Schema::table('site_modules', function (Blueprint $table) {
                $table->dropColumn('guid');
            });
        }

        if (Schema::hasColumn('site_snippets', 'moduleguid')) {
            Schema::table('site_snippets', function (Blueprint $table) {
                $table->dropColumn('moduleguid');
            });
        }

        if (Schema::hasColumn('site_plugins', 'moduleguid')) {
            Schema::table('site_plugins', function (Blueprint $table) {
                $table->dropColumn('moduleguid');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (!Schema::hasTable('site_module_depobj')) {
            Schema::create('site_module_depobj', function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('module')->default(0);
                $table->integer('resource')->default(0);
                $table->integer('type')->default(0)->comment('10-chunks, 20-docs, 30-plugins, 40-snips, 50-tpls, 60-tvs');
            });
        }

        if (!Schema::hasColumn('site_modules', 'enable_sharedparams')) {
            Schema::table('site_modules', function (Blueprint $table) {
                $table->boolean('enable_sharedparams')->default(0);
            });
        }

        if (!Schema::hasColumn('site_modules', 'guid')) {
            Schema::table('site_modules', function (Blueprint $table) {
                $table->string('guid', 32)->nullable()->default('')->comment('globally unique identifier');
            });
        }

        if (!Schema::hasColumn('site_snippets', 'moduleguid')) {
            Schema::table('site_snippets', function (Blueprint $table) {
                $table->string('moduleguid', 32)->default('')->comment('GUID of module from which to import shared parameters');
            });
        }

        if (!Schema::hasColumn('site_plugins', 'moduleguid')) {
            Schema::table('site_plugins', function (Blueprint $table) {
                $table->string('moduleguid', 32)->nullable()->default('')->comment('GUID of module from which to import shared parameters');
            });
        }
    }
};
