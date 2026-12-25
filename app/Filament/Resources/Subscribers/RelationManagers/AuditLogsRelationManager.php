<?php

namespace App\Filament\Resources\Subscribers\RelationManagers;

use App\Filament\Resources\AuditLogs\AuditLogResource;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

class AuditLogsRelationManager extends RelationManager
{
    protected static string $relationship = 'auditLogs';

    protected static ?string $title = 'الخط الزمني';

    public function table(Table $table): Table
    {
        // Secondary sales and purchases never show on the subscriber (older entries carried his id).
        return AuditLogResource::table($table)->filters([])
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'subscriber'])->where('action', 'not like', 'secondary\\_sale%'));
    }
}
