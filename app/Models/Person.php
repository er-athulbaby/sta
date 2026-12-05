<?php

namespace App\Models;

use App\Enums\AppliesTo;
use App\Enums\PersonGender;
use App\Enums\PersonType;
use App\Enums\StaArea;
use App\Models\Concerns\BelongsToAssociation;
use App\Models\Concerns\RenamesAttachments;
use App\Support\Sta;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Person extends Model
{
    use BelongsToAssociation, HasFactory, LogsActivity, RenamesAttachments;

    public const FILE_COLUMNS = ['photo_path' => 'photo', 'passport_scan_path' => 'passport', 'cpr_front_path' => 'cpr_front',
        'cpr_back_path' => 'cpr_back', 'cpr_reader_path' => 'cpr_reader', 'wada_certificate_path' => 'wada'];

    public const ATHLETE_ONLY = ['address', 'guardian_name', 'guardian_relationship', 'guardian_phone_cc', 'guardian_phone', 'guardian_email',
        'wada_certificate_path', 'medical_clearance_expiry', 'insurance_policy_no', 'consent_data', 'consent_media', 'consent_medical'];

    public const OFFICIAL_ONLY = ['function', 'languages', 'meal_requirement', 'decl_conduct', 'decl_antidoping', 'decl_data_sharing'];

    /** Encrypted, unlogged columns. */
    public const MEDICAL = ['blood_group', 'insurance_policy_no', 'allergies', 'chronic_conditions', 'medication'];

    /** Everything hidden from STA without view_medical: kept out of the audit log and the form fill. */
    public const MEDICAL_GATED = [...self::MEDICAL, 'medical_clearance_expiry', 'meal_requirement', 'wada_certificate_path'];

    public const CONSENTS = ['consent_data', 'consent_media', 'consent_medical', 'decl_conduct', 'decl_antidoping', 'decl_data_sharing'];

    /** Columns the final Save requires; "Save as draft" may leave them empty (so they also count in missingFields()). */
    public const SAVE_REQUIRED = ['dob', 'gender', 'nationality', 'passport_no', 'passport_expiry', 'function'];

    public const REQUIRED_FOR_COMPLETE = [
        // The fields before full_name are required by the final Save, but a person saved as a draft may still lack them.
        'athlete' => ['dob' => 'Date of birth', 'gender' => 'Gender', 'nationality' => 'Nationality', 'passport_no' => 'Passport number',
            'passport_expiry' => 'Passport expiry', 'full_name' => 'Full name', 'photo_path' => 'Photo', 'passport_issuing_country' => 'Passport issuing country',
            'passport_issue_date' => 'Passport issue date', 'passport_scan_path' => 'Passport scan'],
        'official' => ['dob' => 'Date of birth', 'gender' => 'Gender', 'nationality' => 'Nationality', 'passport_no' => 'Passport number',
            'passport_expiry' => 'Passport expiry', 'function' => 'Position', 'full_name' => 'Full name', 'photo_path' => 'Photo', 'passport_issuing_country' => 'Passport issuing country',
            'passport_issue_date' => 'Passport issue date', 'passport_scan_path' => 'Passport scan', 'phone' => 'Mobile',
            'whatsapp' => 'WhatsApp', 'email' => 'Email', 'emergency_name' => 'Emergency contact name',
            'emergency_relationship' => 'Emergency contact relationship', 'emergency_phone' => 'Emergency phone'],
    ];

    protected $fillable = [
        'association_id', 'type', 'first_name', 'second_name', 'third_name', 'last_name', 'photo_path',
        'passport_no', 'passport_expiry', 'passport_scan_path', 'passport_scan_extra', 'cpr_no', 'cpr_expiry', 'cpr_front_path',
        'nationality', 'dob', 'gender', 'height_cm', 'weight_kg', 'function', 'phone', 'email', 'is_active',
        'full_name', 'passport_issuing_country', 'passport_issue_date', 'cpr_back_path', 'cpr_reader_path',
        'wada_certificate_path', 'fit', 'chest_cm', 'waist_cm', 'phone_cc', 'whatsapp_same', 'whatsapp_cc', 'whatsapp',
        'address', 'emergency_name', 'emergency_relationship', 'emergency_phone_cc', 'emergency_phone',
        'guardian_name', 'guardian_relationship', 'guardian_phone_cc', 'guardian_phone', 'guardian_email',
        'languages', 'blood_group', 'medical_clearance_expiry', 'insurance_policy_no', 'allergies',
        'chronic_conditions', 'medication', 'meal_requirement',
        'consent_data', 'consent_media', 'consent_medical', 'decl_conduct', 'decl_antidoping', 'decl_data_sharing',
        'checked_by', 'checked_at',
    ];

    /** The required tick at the end of the Person + Passport part of every person form (full form and side panels). */
    public const CROSS_CHECK_LABEL = 'I have cross-checked the person and passport details against the passport';

    public const CROSS_CHECK_MESSAGE = 'Tick the cross-check box to confirm the person and passport details before saving.';

    /** Mirror the DB defaults of the NOT NULL *_cc columns. */
    protected $attributes = ['phone_cc' => '+973', 'whatsapp_cc' => '+973', 'emergency_phone_cc' => '+973', 'guardian_phone_cc' => '+973'];

    protected $hidden = ['passport_no_hash', 'cpr_no_hash'];

    /** @var array<int, string> */
    public array $visaPathsToDelete = [];

    /** @var array<int, string> passport_scan_extra before this save (captured in `saving`) */
    public array $oldPassportScanExtra = [];

    protected function casts(): array
    {
        return [
            ...array_fill_keys(self::MEDICAL, 'encrypted'),
            ...array_fill_keys(self::CONSENTS, 'boolean'),
            ...array_fill_keys(array_map(fn ($c) => $c.'_at', self::CONSENTS), 'datetime'),
            'passport_issue_date' => 'date',
            'passport_scan_extra' => 'array',
            'medical_clearance_expiry' => 'date',
            'whatsapp_same' => 'boolean',
            'type' => PersonType::class,
            'gender' => PersonGender::class,
            'passport_no' => 'encrypted',
            'cpr_no' => 'encrypted',
            'passport_expiry' => 'date',
            'cpr_expiry' => 'date',
            'dob' => 'date',
            'weight_kg' => 'decimal:1',
            'is_active' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Person $person) {
            $person->passport_no_hash = filled($person->passport_no) ? self::blindIndex($person->passport_no) : null;
            $person->cpr_no_hash = filled($person->cpr_no) ? self::blindIndex($person->cpr_no) : null;
            $clear = $person->type === PersonType::Athlete ? self::OFFICIAL_ONLY : self::ATHLETE_ONLY;
            foreach ($clear as $column) {
                // ponytail: *_cc columns are NOT NULL with a +973 default, so reset them to that instead of null.
                $person->{$column} = in_array($column, self::CONSENTS, true) ? false : (str_ends_with($column, '_cc') ? '+973' : null);
            }
            // The main scan is what completeness and the OCR look at first: when it goes, the first other page takes its place.
            $person->oldPassportScanExtra = $person->getOriginal('passport_scan_extra') ?? [];
            $extra = array_values(array_filter($person->passport_scan_extra ?? []));
            if (blank($person->passport_scan_path) && $extra) {
                $person->passport_scan_path = array_shift($extra);
            }
            $person->passport_scan_extra = $extra ?: null;
            if ($person->whatsapp_same) {
                $person->whatsapp_cc = $person->phone_cc;
                $person->whatsapp = $person->phone;
            }
            foreach (self::CONSENTS as $column) {
                if ($person->isDirty($column)) {
                    $person->{$column.'_at'} = $person->{$column} ? now() : null;
                }
            }
        });

        // Deleted people are hard-deleted, so the counter lives on the association (row-locked) to never reuse a number.
        static::creating(function (Person $person) {
            DB::transaction(function () use ($person) {
                $association = Association::query()->whereKey($person->association_id)->lockForUpdate()->firstOrFail();
                $official = $person->type === PersonType::Official;
                $column = $official ? 'last_official_seq' : 'last_athlete_seq';
                $seq = $association->{$column} + 1;
                $association->forceFill([$column => $seq])->saveQuietly();
                $person->seq = $seq;
                $person->code = sprintf('%s-%s-%04d', $association->code, $official ? 'TO' : 'AT', $seq);
            });
        });

        // Sizes of items that no longer apply to the new type go stale; deactivated items are kept on purpose.
        static::saved(function (Person $person) {
            if ($person->wasChanged('type')) {
                $person->sizes()->whereHas('clothingItem', fn ($q) => $q->whereNotIn('applies_to', [AppliesTo::Both->value, $person->type->value]))->delete();
            }
        });

        // Other passport pages keep their upload names (RenamesAttachments handles single paths); removed ones are deleted here.
        static::saved(function (Person $person) {
            if ($person->wasChanged('passport_scan_extra')) {
                $gone = array_diff($person->oldPassportScanExtra, $person->passportScans());
                Storage::disk(config('filesystems.private'))->delete(array_values($gone));
            }
        });

        // Visas cascade in the DB, so their file paths must be read before the row goes.
        static::deleting(function (Person $person) {
            $person->visaPathsToDelete = $person->visas()->pluck('copy_path')->filter()->all();
        });

        static::deleted(function (Person $person) {
            $paths = array_filter(array_map(fn ($c) => $person->{$c}, array_keys(self::FILE_COLUMNS)));
            Storage::disk(config('filesystems.private'))->delete([...$paths, ...($person->passport_scan_extra ?? []), ...$person->visaPathsToDelete]);
        });
    }

    protected function attachmentColumns(): array
    {
        return self::FILE_COLUMNS;
    }

    protected function attachmentPrefix(): string
    {
        return $this->code;
    }

    // ponytail: HMAC keyed by APP_KEY; rotating APP_KEY requires re-computing both *_hash columns (artisan command when needed).
    public static function blindIndex(string $number): string
    {
        return hash_hmac('sha256', strtoupper(preg_replace('/\s+/', '', $number)), config('app.key'));
    }

    /**
     * The one people search (registry lists, Long List picker): every word partly matches a name part, the full name or the
     * code (any case); a CPR or passport number matches exactly, spaces and case ignored (blind index).
     */
    public function scopeSearchTerm(Builder $query, string $term): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }
        $hash = self::blindIndex($term);
        $query->where(fn (Builder $q) => $q
            ->where(function (Builder $q) use ($term) {
                foreach (preg_split('/\s+/', $term) as $word) {
                    $q->whereAny(['first_name', 'second_name', 'third_name', 'last_name', 'full_name', 'code'], 'like', "%{$word}%");
                }
            })
            ->orWhere('passport_no_hash', $hash)->orWhere('cpr_no_hash', $hash));
    }

    /** System-wide check (bypasses the association scope and Filament's tenant scope) used by form validation. */
    public static function documentExists(string $hashColumn, string $number, ?int $ignoreId = null): bool
    {
        return static::withoutGlobalScopes()
            ->where($hashColumn, self::blindIndex($number))
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();
    }

    /** @return array{checked_by: ?int, checked_at: CarbonInterface} merged into every form save (the tick is required each time) */
    public static function crossCheckStamp(): array
    {
        return ['checked_by' => auth()->id(), 'checked_at' => now()];
    }

    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** "Cross-checked by {name} on {date}"; null for people never saved through a form (e.g. imported). */
    public function crossCheckNote(): ?string
    {
        return $this->checked_at ? 'Cross-checked by '.($this->checkedBy?->name ?? 'a removed user').' on '.Sta::date($this->checked_at) : null;
    }

    public function visas(): HasMany
    {
        return $this->hasMany(PersonVisa::class);
    }

    public function injuries(): HasMany
    {
        return $this->hasMany(PersonInjury::class);
    }

    public function sizes(): HasMany
    {
        return $this->hasMany(PersonSize::class);
    }

    /** @return list<string> every passport scan file: the main one first, then the other pages */
    public function passportScans(): array
    {
        return array_values(array_filter([$this->passport_scan_path, ...($this->passport_scan_extra ?? [])]));
    }

    public function fullName(): string
    {
        return collect([$this->first_name, $this->second_name, $this->third_name, $this->last_name])->filter()->implode(' ');
    }

    /** null for a draft saved without a date of birth */
    public function age(?CarbonInterface $on = null): ?int
    {
        return $this->dob === null ? null : (int) $this->dob->diffInYears($on ?? now());
    }

    /** @return array<int, string> clothing_item_id => size */
    public function sizesMap(): array
    {
        return $this->sizes()->pluck('size', 'clothing_item_id')->all();
    }

    /** @param array<int|string, ?string> $sizes clothing_item_id => size (null removes) */
    public function syncSizes(array $sizes): void
    {
        $items = ClothingItem::whereKey(array_keys($sizes))->get()->keyBy('id');

        DB::transaction(function () use ($sizes, $items) {
            foreach ($sizes as $itemId => $size) {
                if (blank($size)) {
                    $this->sizes()->where('clothing_item_id', $itemId)->delete();

                    continue;
                }
                $item = $items->get((int) $itemId);
                if (! $item || ! $item->applies_to->includes($this->type) || ! $item->hasSize($size)) {
                    throw ValidationException::withMessages(["sizes.$itemId" => 'Choose a size from the list for this item.']);
                }
                $this->sizes()->updateOrCreate(['clothing_item_id' => $item->id], ['size' => $size]);
            }
        });
    }

    public function fieldValues(): HasMany
    {
        return $this->hasMany(PersonFieldValue::class)->orderBy('id'); // stable order (SQLite would follow the unique index)
    }

    /** @return array<int, string> extra_field_id => value; with a user, sensitive fields the user may not see are left out */
    public function extraValues(?User $user = null): array
    {
        $hidden = $user && ! self::canViewMedical($user) ? ExtraField::where('sensitive', true)->pluck('id')->all() : [];

        return $this->fieldValues->whereNotIn('extra_field_id', $hidden)->pluck('value', 'extra_field_id')->all();
    }

    /**
     * The only write path for extra values (form, import). Blank deletes. Unknown or inactive fields, fields of the other
     * type and, with a user, sensitive fields the user may not see are skipped. One audit entry; sensitive values are never
     * logged. All or nothing: an invalid value leaves no writes and no audit entry.
     *
     * @param  array<int|string, mixed>  $values  extra_field_id => raw value
     */
    public function syncExtraValues(array $values, ?User $user = null): void
    {
        DB::transaction(fn () => $this->writeExtraValues($values, $user));
    }

    private function writeExtraValues(array $values, ?User $user): void
    {
        $fields = ExtraField::active()->whereKey(array_keys($values))->get()->keyBy('id');
        $old = $this->fieldValues()->pluck('value', 'extra_field_id');
        $changes = [];
        $sensitiveChanged = false;

        foreach ($values as $id => $raw) {
            $field = $fields->get((int) $id);
            if (! $field || ! $field->applies_to->includes($this->type) || ($user && ! $field->visibleTo($user))) {
                continue;
            }
            $value = $field->normalise($raw);
            $validator = Validator::make(['value' => $value], ['value' => $field->rules()], [], ['value' => $field->label]);
            if ($validator->fails()) {
                throw ValidationException::withMessages(["extra.{$field->id}" => $validator->errors()->first('value')]);
            }
            $before = $old[$field->id] ?? null;
            if ($value === $before) {
                continue;
            }
            $value === null
                ? $this->fieldValues()->where('extra_field_id', $field->id)->delete()
                : $this->fieldValues()->updateOrCreate(['extra_field_id' => $field->id], ['value' => $value]);
            if ($field->sensitive) {
                $sensitiveChanged = true;
            } else {
                $changes[$field->key] = ['old' => $before, 'new' => $value];
            }
        }
        $this->unsetRelation('fieldValues');

        if ($changes || $sensitiveChanged) {
            activity()->performedOn($this)->event('updated')
                ->withProperties(array_filter(['extra_fields' => $changes, 'sensitive_changed' => $sensitiveChanged ?: null]))
                ->log('extra fields updated');
        }
    }

    /** @return array<int, string> */
    public function missingFields(): array
    {
        $values = $this->fieldValues->pluck('value', 'extra_field_id');

        return collect(self::REQUIRED_FOR_COMPLETE[$this->type->value])
            ->filter(fn (string $label, string $column) => blank($this->{$column}))->values()
            ->merge(ExtraField::requiredFor($this->type)->reject(fn (ExtraField $f) => $values->has($f->id))->pluck('label'))
            ->all();
    }

    /**
     * missingFields() as the game phases (Long List, Short List) see it: team officials are never flagged or held back for
     * missing details there; the registry still shows theirs. @return array<int, string>
     */
    public function entryMissingFields(): array
    {
        return $this->type === PersonType::Official ? [] : $this->missingFields();
    }

    public function isComplete(): bool
    {
        return $this->missingFields() === [];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept(['passport_no', 'cpr_no', ...self::MEDICAL_GATED])
            ->logOnlyDirty();
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $changed = array_keys(array_filter([
            'passport_no' => $this->wasChanged('passport_no_hash'),
            'cpr_no' => $this->wasChanged('cpr_no_hash'),
        ]));
        if ($eventName === 'updated' && $changed) {
            $activity->properties = $activity->properties->put('documents_changed', $changed);
        }
        if ($eventName === 'updated' && collect(self::MEDICAL_GATED)->contains(fn ($c) => $this->wasChanged($c))) {
            $activity->properties = $activity->properties->put('medical_changed', true);
        }
    }

    public static function canViewMedical(?User $user): bool
    {
        return $user !== null && ($user->role->isAssociationRole() || StaArea::Medical->can(user: $user));
    }
}
