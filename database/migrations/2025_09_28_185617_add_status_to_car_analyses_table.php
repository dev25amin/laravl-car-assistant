<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('car_analyses', function (Blueprint $table) {
            $table->string('status')->default('pending')->after('analysis_result'); // pending, processing, completed, failed
        });
    }

    public function down()
    {
        Schema::table('car_analyses', function (Blueprint $table) {
            $table->dropColumn('status');
        });
    }
};