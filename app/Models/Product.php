<?php

namespace App\Models;

use App\Helpers\Helpers;
use App\Support\ProductBatch;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Cviebrock\EloquentSluggable\Sluggable;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Product extends Model implements HasMedia
{
    use Sluggable, HasApiTokens, HasFactory, SoftDeletes, Notifiable, InteractsWithMedia;

    protected $primaryKey = 'id';

    /**
     * The Products that are mass assignable.
     *
     * @var array<int, string>
     */

    protected $fillable = [
        'name',
        'short_description',
        'description',
        'type',
        'unit',
        'quantity',
        'weight',
        'price',
        'sale_price',
        'discount',
        'sku',
        'product_thumbnail_id',
        'stock_status',
        'visible_time',
        'meta_title',
        'meta_description',
        'product_meta_image_id',
        'size_chart_image_id',
        'is_sale_enable',
        'sale_starts_at',
        'sale_expired_at',
        'is_external',
        'slug',
        'is_return',
        'is_free_shipping',
        'shipping_days',
        'is_random_related_products',
        'tax_id',
        'store_id',
        'status',
        'is_approved',
        'estimated_delivery_text',
        'return_policy_text',
        'safe_checkout',
        'secure_checkout',
        'social_share',
        'encourage_order',
        'encourage_view',
        'external_url',
        'external_button_text',
        'hsn_code',
        'barcode',
        'cost',
        'default_variation_id',
        'created_by_id',
        'is_category_top',
        'maximum_purchase_limit',
        'minimum_purchase_limit',
        'is_trending',
        'is_bestselling',
        'badge_text',
        'is_custom_badge',
        'custom_badges'
    ];

    protected $with = [
        'variations',
        'product_thumbnail',
        'product_meta_image',
        'product_galleries',
        'attributes',
        'categories:id,name,slug,type,status',
        'tags:id,name,slug,status',
        'default_variation'
    ];

    protected $withCount = [
        'orders',
        'reviews'
    ];

    protected $appends = [
        'user_review',
        'can_review',
        'rating_count',
        'order_amount',
        'review_ratings',
        'related_products',
        'cross_sell_products',
        'margin',
        'bestselling',
        'badge',
    ];

    protected $hidden = [
        'deleted_at',
        'updated_at',
        'description',
        'cross_products',
        'similar_products',
        'meta_description',
    ];

    protected $casts = [
        'product_thumbnail_id' => 'integer',
        'size_chart_image_id' => 'integer',
        'quantity' => 'integer',
        'weight' => 'integer',
        'price' => 'float',
        'sale_price' => 'float',
        'discount' => 'float',
        'shipping_days' => 'integer',
        'show_stock_quantity' => 'integer',
        'tax_id' => 'integer',
        'store_id' => 'integer',
        'is_cod' => 'integer',
        'is_external' => 'integer',
        'is_free_shipping' => 'integer',
        'is_return' => 'integer',
        'is_changeable' => 'integer',
        'is_sale_enable' => 'integer',
        'is_random_related_products' => 'integer',
        'maximum_purchase_limit' => 'integer',
        'minimum_purchase_limit' => 'integer',
        'is_trending' => 'integer',
        'is_custom_badge' => 'integer',
        'custom_badges' => 'array',
        'is_bestselling' => 'integer',
        'is_category_top' => 'integer',
        'badge_text' => 'string',
        'status' => 'integer',
        'is_approved' => 'integer',
        'reviews_count' => 'integer',
        'rating_count' => 'float',
        'safe_checkout' => 'integer',
        'secure_checkout' => 'integer',
        'social_share' => 'integer',
        'encourage_order' => 'integer',
        'encourage_view' => 'integer',
        'cost' => 'float',
        'default_variation_id' => 'integer',
        'cross_sell_products' => 'array'
    ];

    public static function boot()
    {
        parent::boot();
        static::saving(function ($model) {
            $model->created_by_id = Helpers::getCurrentUserId();
            if (!$model->store_id && Helpers::isUserLogin() && Helpers::getCurrentRoleName() == \App\Enums\RoleEnum::VENDOR) {
                $model->store_id = Helpers::getCurrentVendorStoreId();
            }
            if (!$model->store_id && request()) {
                $headerStoreId = request()->header('X-Store-Id') ?: request()->input('store_id');
                if ($headerStoreId) {
                    $model->store_id = (int) $headerStoreId;
                }
            }
        });
    }

    /** Lets products loaded together share their lookups, see ProductBatch */
    public function newCollection(array $models = [])
    {
        ProductBatch::register($models);

        return parent::newCollection($models);
    }

    /** True when the full products behind an id list are loaded or will be in the response */
    private function usesFullRelation(string $relation): bool
    {
        return $this->relationLoaded($relation) || !in_array($relation, $this->getHidden(), true);
    }

    public function featured_product(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(FeaturedProduct::class, 'product_id');
    }

    public function getIsFeaturedAttribute()
    {
        return $this->featured_product()->exists() ? 1 : 0;
    }

    public function trending_product(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TrendingProduct::class, 'product_id');
    }

    public function getIsTrendingAttribute()
    {
        return !empty($this->attributes['is_trending']) ? 1 : 0;
    }

    public function bestselling_product(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(BestsellingProduct::class, 'product_id');
    }

    public function getBestsellingAttribute()
    {
        return (!empty($this->attributes['is_bestselling']) || !empty($this->attributes['bestselling'])) ? 1 : 0;
    }

    public function getIsBestsellingAttribute()
    {
        return $this->getBestsellingAttribute();
    }

    public function getBadgeAttribute()
    {
        if (is_array($this->custom_badges)) {
            foreach ($this->custom_badges as $badge) {
                $enabled = !empty($badge['enabled']);
                $name = isset($badge['name']) ? trim((string) $badge['name']) : '';
                if ($enabled && $name !== '') {
                    return (object) [
                        'text' => strtoupper($name),
                        'bg_color' => '#8B5CF6',
                        'text_color' => '#FFFFFF'
                    ];
                }
            }
        }

        if ((bool) $this->is_custom_badge && !empty(trim((string) $this->badge_text))) {
            return (object) [
                'text' => strtoupper(trim((string) $this->badge_text)),
                'bg_color' => '#8B5CF6',
                'text_color' => '#FFFFFF'
            ];
        }

        $is_trending = (bool) $this->is_trending;
        $is_bestselling = (bool) $this->bestselling;

        if ($is_trending && $is_bestselling) {
            return (object) [
                'text' => 'TRENDING / BEST SELLING',
                'bg_color' => '#FF6B6B',
                'text_color' => '#FFFFFF'
            ];
        }
        if ($is_trending) {
            return (object) [
                'text' => 'TRENDING',
                'bg_color' => '#FF6B6B',
                'text_color' => '#FFFFFF'
            ];
        }
        if ($is_bestselling) {
            return (object) [
                'text' => 'BESTSELLER',
                'bg_color' => '#4DA2FF',
                'text_color' => '#FFFFFF'
            ];
        }
        return null;
    }

    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name',
                'onUpdate' => true,
            ]
        ];
    }

    /**
     * @return Int
     */
    public function getId($request)
    {
        return ($request->id) ? $request->id : $request->route('product')->id;
    }

    /**
     * @return BelongsTo
     */
    public function product_thumbnail(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'product_thumbnail_id');
    }

    /**
     * @return BelongsTo
     */
    public function size_chart_image(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'size_chart_image_id');
    }

    /**
     * @return BelongsTo
     */
    public function product_meta_image(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'product_meta_image_id');
    }

    /**
     * @return BelongsTo
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * @return BelongsTo
     */
    public function consumer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consumer_id');
    }

    /**
     * @return BelongsTo
     */
    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class, 'tax_id');
    }

    /**
     * @return BelongsToMany
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'product_categories');
    }

    /**
     * @return BelongsToMany
     */
    public function product_galleries(): BelongsToMany
    {
        return $this->belongsToMany(Attachment::class, 'product_images');
    }

    /**
     * @return BelongsToMany
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'product_tags');
    }

    /**
     * @return HasMany
     */
    public function variations(): HasMany
    {
        return $this->hasMany(Variation::class, 'product_id');
    }

    /**
     * @return BelongsTo
     */
    public function default_variation(): BelongsTo
    {
        return $this->belongsTo(Variation::class, 'default_variation_id');
    }

    /**
     * @return HasMany
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class, 'product_id');
    }

    /**
     * @return HasMany
     */
    public function wishlist(): HasMany
    {
        return $this->hasMany(Wishlist::class, 'product_id');
    }

    /**
     * @return HasMany
     */
    public function cart(): HasMany
    {
        return $this->hasMany(Cart::class, 'product_id');
    }

    /**
     * @return BelongsToMany
     */
    public function attributes(): BelongsToMany
    {
        return $this->belongsToMany(Attribute::class, 'product_attributes')->with('attribute_values');
    }

    /**
     * @return BelongsToMany
     */
    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_products');
    }

    /**
     * @return BelongsToMany
     */
    public function similar_products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'related_products', 'related_product_id');
    }

    /**
     * @return BelongsToMany
     */
    public function cross_products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'cross_sell_products', 'cross_sell_product_id');
    }

    public function getRelatedProductsAttribute()
    {
        if ($this->usesFullRelation('similar_products')) {
            return collect($this->similar_products)->pluck('id')->all();
        }

        return ProductBatch::for($this)->relatedIds($this);
    }

    public function getCrossSellProductsAttribute()
    {
        if ($this->usesFullRelation('cross_products')) {
            return collect($this->cross_products)->pluck('id')->all();
        }

        return ProductBatch::for($this)->crossSellIds($this);
    }

    public function getOrderAmountAttribute()
    {
        $request = app('request');
        return ProductBatch::for($this)->orderAmount($this, $request->filter_by);
    }

    public function getOrdersCountAttribute()
    {
        $request = app('request');
        return ProductBatch::for($this)->orderCount($this, $request->filter_by);
    }

    public function getReviewRatingsAttribute()
    {
        $ratings = $this->batchedReviews()->countBy('rating');

        return array_map(fn ($rating) => $ratings->get($rating, 0), range(1, 5));
    }

    public function getRatingCountAttribute()
    {
        return $this->batchedReviews()->avg('rating');
    }

    private function batchedReviews()
    {
        if (!$this->relationLoaded('reviews')) {
            ProductBatch::for($this)->loadReviews();
        }

        return $this->reviews;
    }

    public function getCanReviewAttribute()
    {
        if (Helpers::isUserLogin()) {
            return Helpers::canReview(Helpers::getCurrentUserId(), $this->id);
        }

        return false;
    }

    public function getUserReviewAttribute()
    {
        if (Helpers::isUserLogin()) {
            return $this->batchedReviews()->firstWhere('consumer_id', Helpers::getCurrentUserId());
        }
    }

    /**
     * @return Float
     */
    public function getMarginAttribute(): float
    {
        return (float) ($this->sale_price - $this->cost);
    }
}
