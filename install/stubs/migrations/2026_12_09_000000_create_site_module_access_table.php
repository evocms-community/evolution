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
        if (Schema::hasTable('site_module_access')) {
            return;
        }

		Schema::create('site_module_access', function(Blueprint $table)
		{
			$table->increments('id');
			$table->integer('module')->default(0);
			$table->integer('usergroup')->default(0);
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('site_module_access');
	}

};
