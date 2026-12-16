<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('stock_damage_events', function (Blueprint $table) {
            $table->foreignId('source_damage_event_id')->nullable()->after('id')
                ->constrained('stock_damage_events')->restrictOnDelete();
        });

        // Só associa trocas antigas quando existe uma única ocorrência compatível.
        foreach (DB::table('stock_damage_events')->where('kind', 'supplier_replacement')->whereNull('source_damage_event_id')->orderBy('id')->get() as $replacement) {
            $candidates = DB::table('stock_damage_events')
                ->where('product_id', $replacement->product_id)
                ->whereIn('kind', ['detected', 'receipt', 'exchange', 'refund'])
                ->whereNull('cancelled_at')
                ->where('created_at', '<=', $replacement->created_at)
                ->get();
            $eligible = $candidates->filter(function ($source) use ($replacement) {
                $alreadyReplaced = (int) DB::table('stock_damage_events')->where('source_damage_event_id', $source->id)->sum('quantity');
                return $source->quantity - $alreadyReplaced >= $replacement->quantity;
            });
            if ($eligible->count() === 1) {
                DB::table('stock_damage_events')->where('id', $replacement->id)
                    ->update(['source_damage_event_id' => $eligible->first()->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('stock_damage_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_damage_event_id');
        });
    }
};
