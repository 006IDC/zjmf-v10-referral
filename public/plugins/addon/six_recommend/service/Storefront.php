<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Public product shelf for one channel. Attribution happens only on product click. */
final class Storefront
{
    private static function channel(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $token) || !Personal::enabled()) return null;
        $row = Db::name(Schema::name('channel'))->where('token', $token)->where('active', 1)->find();
        if (!$row) return null;
        // Match Channels::visit eligibility without recording a visit on a shelf view.
        $boundProduct = (int)$row['product_id'];
        if ($boundProduct > 0 && (!Catalog::landingFor($boundProduct)
            || !Db::name('product')->where('id', $boundProduct)->where('hidden', 0)->count())) return null;
        $owner = Db::name(Schema::name('promoter'))->where('id', $row['promoter_id'])->find();
        if (!$owner || !Db::name('client')->where('id', $owner['client_id'])->where('status', 1)->count()
            || !Personal::validLink((string)$owner['identify'])) return null;
        return $row;
    }

    private static function featured(int $productId = 0): array
    {
        $products = [];
        foreach (Catalog::featured() as $product) {
            $id = (int)$product['product_id'];
            if ($productId && $productId !== $id) continue;
            // Catalogue paths can change after listing; only use a currently safe, enabled landing.
            $path = Catalog::landingFor($id);
            if ($path !== null) $products[$id] = ['id' => $id, 'name' => (string)$product['name'], 'path' => $path];
        }
        return $products;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function page(string $token): ?string
    {
        $channel = self::channel($token);
        if (!$channel) return null;
        $products = self::featured((int)$channel['product_id']);
        $title = '精选产品推荐';
        $cards = '';
        foreach ($products as $product) {
            $href = '/referral-shop-go/'.$token.'/'.$product['id'];
            $cards .= '<article class="sr-shop-card"><span class="sr-shop-kicker">精选产品</span><h2>'.self::escape($product['name']).'</h2><a href="'.self::escape($href).'">查看产品 <span aria-hidden="true">↗</span></a></article>';
        }
        if ($cards === '') $cards = '<p class="sr-shop-empty">当前暂无可推荐的商品，请稍后再来。</p>';
        return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>'.$title.'</title><link rel="stylesheet" href="/plugins/addon/six_recommend/template/assets/storefront.css?v=1.2.0"></head><body><main class="sr-shop"><header class="sr-shop-hero"><p class="sr-shop-label">精选 · 云产品</p><h1>'.$title.'</h1><p>挑选适合自己的产品，点击卡片查看详情与购买方式。</p></header><section class="sr-shop-grid" aria-label="推荐商品">'.$cards.'</section><footer>商品详情与价格以站内实际页面为准。</footer></main></body></html>';
    }

    public static function go(string $token, int $productId): ?string
    {
        $channel=self::channel($token);
        if (!$channel || $productId<=0 || ((int)$channel['product_id']>0 && (int)$channel['product_id']!==$productId)) return null;
        $product = self::featured($productId)[$productId] ?? null;
        if (!$product) return null;
        // Recheck through the existing attribution path immediately before redirecting.
        if (!Channels::visit($token)) return null;
        return $product['path'];
    }
}
