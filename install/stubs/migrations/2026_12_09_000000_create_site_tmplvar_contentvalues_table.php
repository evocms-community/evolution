<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('site_tmplvar_contentvalues')) {
            return;
        }

        Schema::create('site_tmplvar_contentvalues', function (Blueprint $table) {
            $table->integer('id', true);
            $table->integer('tmplvarid')->default(0)->comment('Template Variable id');
            $table->integer('contentid')->default(0)->comment('Site Content Id');
            $table->mediumText('value')->nullable();

            $table->index('tmplvarid', 'idx_tmplvarid');
            $table->index('contentid', 'idx_contentid');
            $table->unique(['tmplvarid', 'contentid'], 'uq_tmplvarid_contentid');
            $table->fulltext('value', 'ft_value');
        });

        // MySQL/MariaDB supports prefix indexes, PostgreSQL does not.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $tableName = DB::getTablePrefix() . 'site_tmplvar_contentvalues';
            DB::statement('CREATE INDEX idx_tmplvarid_value_prefix ON ' . $tableName . ' (tmplvarid, value(50))');
            DB::statement('CREATE INDEX idx_value_prefix ON ' . $tableName . ' (value(50))');
            DB::statement('CREATE INDEX idx_tmplvarid_contentid_value_prefix ON ' . $tableName . ' (tmplvarid, contentid, value(50))');
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('site_tmplvar_contentvalues');
    }
};
