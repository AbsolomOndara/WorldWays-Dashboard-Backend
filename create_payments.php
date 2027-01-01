<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->string('type', 3);
            $t->string('name');
            $t->string('phone', 12);
            $t->unsignedInteger('amount');
            $t->string('purpose');
            $t->string('channel');
            $t->string('status');
            $t->string('code')->default('-');
            $t->string('checkout_id')->nullable()->unique();
            $t->timestamps();
        });
    }
};
