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
        if (Schema::hasTable('site_tmplvar_templates')) {
            return;
        }

		Schema::create('site_tmplvar_templates', function(Blueprint $table)
		{
			$table->integer('tmplvarid')->default(0)->comment('Template Variable id');
			$table->integer('templateid')->default(0);
			$table->integer('rank')->default(0);
			$table->primary(['tmplvarid','templateid']);
		});
	}


	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public function down()
	{
		Schema::dropIfExists('site_tmplvar_templates');
	}

};
