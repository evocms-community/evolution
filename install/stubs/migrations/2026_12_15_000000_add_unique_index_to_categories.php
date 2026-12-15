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
        if (!Schema::hasTable('categories') || $this->hasUniqueIndex()) {
            return;
        }

        $this->mergeDuplicateCategories();

        Schema::table('categories', function (Blueprint $table) {
            $table->unique('category', 'categories_category_unique');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('categories') && $this->hasUniqueIndex()) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropUnique('categories_category_unique');
            });
        }
    }

    /**
     * Merge categories with the same name before adding the unique index.
     *
     * @return void
     */
    protected function mergeDuplicateCategories()
    {
        $duplicates = DB::table('categories')
            ->select('category', DB::raw('MIN(id) as id'))
            ->groupBy('category')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $elementTables = [
            'site_templates',
            'site_htmlsnippets',
            'site_snippets',
            'site_plugins',
            'site_modules',
            'site_tmplvars',
        ];

        foreach ($duplicates as $duplicate) {
            $duplicateIds = DB::table('categories')
                ->where('category', $duplicate->category)
                ->where('id', '<>', $duplicate->id)
                ->pluck('id')
                ->all();

            if (empty($duplicateIds)) {
                continue;
            }

            foreach ($elementTables as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'category')) {
                    DB::table($table)
                        ->whereIn('category', $duplicateIds)
                        ->update(['category' => $duplicate->id]);
                }
            }

            DB::table('categories')->whereIn('id', $duplicateIds)->delete();
        }
    }

    /**
     * Check whether the unique category index already exists.
     *
     * Uses a raw query because Illuminate 8 does not provide Schema::hasIndex().
     *
     * @return bool
     */
    protected function hasUniqueIndex()
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        $table = $connection->getTablePrefix() . 'categories';

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $indexes = $connection->select(
                'SHOW INDEX FROM ' . $connection->getQueryGrammar()->wrapTable('categories')
            );

            return collect($indexes)->contains(function ($index) {
                return ($index->Key_name ?? null) === 'categories_category_unique';
            });
        }

        if ($driver === 'pgsql') {
            $indexes = $connection->select(
                'SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?',
                [$table]
            );

            return collect($indexes)->contains(function ($index) {
                return ($index->indexname ?? null) === 'categories_category_unique';
            });
        }

        if ($driver === 'sqlite') {
            $indexes = $connection->select('PRAGMA index_list(' . $connection->getQueryGrammar()->wrapTable('categories') . ')');

            return collect($indexes)->contains(function ($index) {
                return ($index->name ?? null) === 'categories_category_unique';
            });
        }

        return false;
    }
};
