<?php

namespace App\Models;

use Spatie\MediaLibrary\HasMedia;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Setting extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia;

    protected $casts = [
        'values' => 'json',
    ];

    /**
     * The values that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'values',
    ];

    /**
     * @return Int
     */
    public function getId($request)
    {
        return ($request->id) ? $request->id : $request->route('settings');
    }

    public function getValuesAttribute($value)
    {
        $values = is_array($value) ? $value : (json_decode($value, true) ?: []);

        if (!isset($values['general'])) {
            $values['general'] = [];
        }
        if (!isset($values['maintenance'])) {
            $values['maintenance'] = [];
        }
        if (!isset($values['delivery'])) {
            $values['delivery'] = [];
        }
        if (!isset($values['delivery']['default_delivery'])) {
            $values['delivery']['default_delivery'] = 1;
        }
        if (!isset($values['delivery']['same_day_intervals'])) {
            $values['delivery']['same_day_intervals'] = [];
        }

        if (!isset($values['general']['default_currency_id'])) {
            $firstCurrency = Currency::first();
            $values['general']['default_currency_id'] = $firstCurrency ? $firstCurrency->id : 1;
        }

        $imageIds = [
            $values['general']['light_logo_image_id'] ?? null,
            $values['general']['dark_logo_image_id'] ?? null,
            $values['general']['favicon_image_id'] ?? null,
            $values['general']['tiny_logo_image_id'] ?? null,
            $values['maintenance']['maintenance_image_id'] ?? null,
        ];
        $images = Attachment::findMany(array_unique(array_filter($imageIds)))->keyBy('id');
        [$lightLogoImage, $darkLogoImage, $faviconImage, $tinyImage, $maintenanceImage]
            = array_map(fn ($id) => $images->get($id), $imageIds);
        $defaultCurrency = Currency::find($values['general']['default_currency_id']);

        $values['general']['light_logo_image'] = $lightLogoImage;
        $values['general']['dark_logo_image'] = $darkLogoImage;
        $values['general']['favicon_image'] = $faviconImage;
        $values['general']['tiny_logo_image'] = $tinyImage;
        $values['general']['default_currency'] = $defaultCurrency;
        $values['maintenance']['maintenance_image'] = $maintenanceImage;

        return $values;
    }

    public function setValuesAttribute($value)
    {
        $this->attributes['values'] = is_array($value) ? json_encode($value) : $value;
    }
}
