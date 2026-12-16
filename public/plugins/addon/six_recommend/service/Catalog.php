<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Catalog
{
    public static function revision(array $row): string
    {
        $fields=['product_id','ratio','amount','renew_ratio','renew_amount','settlement','enabled','sort_order','landing_path'];
        $values=[];
        foreach ($fields as $field) $values[]=(string)($row[$field]??'');
        return hash('sha256',json_encode($values));
    }

    public static function safePath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || strlen($path) > 500 || $path[0] !== '/' || substr($path,0,2)==='//'
            || strpos($path,'\\')!==false || strpos($path,'#')!==false || strpos($path,'%')!==false
            || preg_match('/[\x00-\x20\x7f]/',$path)
            || preg_match('~(?:^|/)\.\.?(/|$)~',$path)) {
            throw new \InvalidArgumentException('请填写同站内以 / 开头的落地页路径');
        }
        return $path;
    }

    public static function landing(int $id, string $path): array
    {
        $path = self::safePath($path);
        return Db::transaction(static function () use ($id,$path) {
            if (!Db::name(Schema::name('product'))->where('product_id',$id)->lock(true)->find()) {
                throw new \DomainException('商品规则不存在');
            }
            Db::execute('INSERT INTO '.Schema::table('product_display').' (product_id,enabled,sort_order,landing_path) VALUES (?,1,0,?)
                ON DUPLICATE KEY UPDATE landing_path=VALUES(landing_path)', [$id,$path]);
            return ['product_id'=>$id,'landing_path'=>$path];
        });
    }

    public static function featured(): array
    {
        return Db::name(Schema::name('product_display'))->alias('d')
            ->join(Schema::name('product').' r','r.product_id=d.product_id')
            ->join('product p','p.id=d.product_id')->where('p.hidden',0)
            ->where('d.enabled',1)->where('d.sort_order','>',0)->where('d.landing_path','<>','')
            ->field('p.id AS product_id,p.name,d.landing_path,d.sort_order')
            ->order('d.sort_order','asc')->order('p.id','asc')->limit(20)->select()->toArray();
    }

    public static function landingFor(int $id): ?string
    {
        $path = Db::name(Schema::name('product_display'))->alias('d')
            ->join(Schema::name('product').' r','r.product_id=d.product_id')
            ->join('product p','p.id=d.product_id')->where('p.hidden',0)
            ->where('d.product_id',$id)->where('d.enabled',1)->where('d.sort_order','>',0)
            ->value('d.landing_path');
        if (!$path) return null;
        try { return self::safePath((string)$path); }
        catch (\InvalidArgumentException $error) { return null; }
    }
    public static function groups(): array
    {
        return Db::name('product_group')->field('id,name,parent_id,hidden')->order('parent_id,id')->select()->toArray();
    }

    public static function products(string $keyword = '', int $groupId = 0, int $page = 1): array
    {
        $groups = self::groups();
        $ids = [];
        if ($groupId > 0) {
            $ids = [$groupId];
            do {
                $old = count($ids);
                foreach ($groups as $group) {
                    if (in_array((int)$group['parent_id'], $ids, true) && !in_array((int)$group['id'], $ids, true)) {
                        $ids[] = (int)$group['id'];
                    }
                }
            } while (count($ids) > $old);
        }
        $query = static function () use ($keyword, $ids) {
            $q = Db::name('product')->alias('p')->leftJoin('product_group g','g.id=p.product_group_id');
            if ($ids) $q->whereIn('p.product_group_id', $ids);
            if ($keyword !== '') {
                if (ctype_digit($keyword)) $q->where(static function ($q) use ($keyword) {
                    $q->where('p.id', (int)$keyword)->whereOr('p.name', 'like', '%'.self::escapeLike($keyword).'%');
                });
                else $q->where('p.name', 'like', '%'.self::escapeLike($keyword).'%');
            }
            return $q;
        };
        $size = 20;
        return ['groups'=>$groups, 'products'=>$query()->field('p.id,p.name,p.product_group_id,p.hidden,g.name AS group_name')
            ->order('p.id','desc')->page($page,$size)->select()->toArray(),
            'total'=>$query()->count(), 'page'=>$page, 'page_size'=>$size];
    }

    private static function escapeLike(string $keyword): string
    {
        return str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $keyword);
    }

    public static function addMany(array $ids, array $rule): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids || count($ids) > 50 || min($ids) < 1) throw new \InvalidArgumentException('每次请选择 1 至 50 件商品');
        return Db::transaction(static function () use ($ids, $rule) {
            $known = Db::name('product')->whereIn('id',$ids)->column('id');
            if (count($known) !== count($ids)) throw new \InvalidArgumentException('所选商品已变更，请刷新后重试');
            $existing = Db::name(Schema::name('product'))->whereIn('product_id',$ids)->column('product_id');
            if ($existing) throw new \DomainException('所选商品已有返佣规则，请单独编辑，批量添加不会覆盖');
            foreach ($ids as $id) Personal::saveRule($rule + ['product_id'=>$id]);
            return ['added'=>count($ids)];
        });
    }

    public static function setEnabled(int $id, bool $enabled): array
    {
        return Db::transaction(static function () use ($id,$enabled) {
            if (!Db::name(Schema::name('product'))->where('product_id',$id)->lock(true)->find()) {
                throw new \DomainException('商品规则不存在');
            }
            Db::execute('INSERT INTO '.Schema::table('product_display').' (product_id,enabled,sort_order) VALUES (?,?,0)
                ON DUPLICATE KEY UPDATE enabled=VALUES(enabled)', [$id,$enabled ? 1 : 0]);
            return ['product_id'=>$id,'enabled'=>$enabled];
        });
    }

    public static function remove(int $id): array
    {
        Db::transaction(static function () use ($id) {
            Db::name(Schema::name('product'))->where('product_id',$id)->delete();
            Db::name(Schema::name('settlement'))->where('product_id',$id)->delete();
            Db::name(Schema::name('product_display'))->where('product_id',$id)->delete();
        });
        return ['product_id'=>$id,'removed'=>true];
    }

    public static function setFeatured(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval',$ids)));
        if (count($ids) > 20 || ($ids && min($ids) < 1)) throw new \InvalidArgumentException('主打商品最多 20 件');
        return Db::transaction(static function () use ($ids) {
            if ($ids) {
                if (Db::name('product')->whereIn('id',$ids)->where('hidden',0)->count()!==count($ids)) {
                    throw new \DomainException('主打商品已隐藏或不存在，请先移出');
                }
                $rows=Db::name(Schema::name('product_display'))->whereIn('product_id',$ids)
                    ->field('product_id,enabled,landing_path')->select()->toArray();
                if (count($rows)!==count($ids)) throw new \DomainException('请先配置每件主打商品的站内落地页');
                foreach ($rows as $row) {
                    if ((int)$row['enabled']!==1) throw new \DomainException('停用商品不能设为主打');
                    self::safePath((string)$row['landing_path']);
                }
                if (Db::name(Schema::name('product'))->whereIn('product_id',$ids)->count()!==count($ids)) {
                    throw new \DomainException('有商品尚未配置返佣规则');
                }
            }
            Db::name(Schema::name('product_display'))->where('sort_order','>',0)->update(['sort_order'=>0]);
            foreach ($ids as $index=>$id) {
                Db::execute('INSERT INTO '.Schema::table('product_display').' (product_id,enabled,sort_order) VALUES (?,1,?)
                    ON DUPLICATE KEY UPDATE sort_order=VALUES(sort_order)', [$id,$index+1]);
            }
            return ['featured'=>$ids];
        });
    }
}
