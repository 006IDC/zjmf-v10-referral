<?php
namespace addon\six_recommend\service;

use think\facade\Db;

final class Promoters
{
    public static function list(string $keyword = '', int $page = 1): array
    {
        $query=static function () use ($keyword) {
            $q=Db::name(Schema::name('promoter'))->alias('p')
                ->join('client c','c.id=p.client_id')
                ->leftJoin(Schema::name('promoter_rate').' r','r.promoter_id=p.id');
            if ($keyword!=='') {
                if (ctype_digit($keyword)) $q->where('p.client_id',(int)$keyword);
                else $q->where('c.username','like','%'.str_replace(['%','_'],['\\%','\\_'],$keyword).'%');
            }
            return $q;
        };
        $total=$query()->count();
        $page=min($page,max(1,(int)ceil($total/20)));
        $rows=$query()->field('p.id,p.client_id,c.username,c.status,p.withdrawable_amount,p.pending_amount,p.active_amount,r.new_ratio,r.renew_ratio')
            ->order('p.id','desc')->page($page,20)->select()->toArray();
        foreach ($rows as &$row) {
            $row['invites']=Db::name(Schema::name('invite'))->where('promoter_id',$row['id'])->count();
            $row['orders']=Db::name(Schema::name())->where('promoter_id',$row['id'])->count();
        }
        unset($row);
        return ['promoters'=>$rows,'page'=>$page,'page_size'=>20,'total'=>$total];
    }

    public static function invited(int $promoterId, int $page=1): array
    {
        if (!Db::name(Schema::name('promoter'))->where('id',$promoterId)->find()) {
            throw new \DomainException('推介人不存在');
        }
        $query=static function () use ($promoterId) {
            return Db::name(Schema::name('invite'))->where('promoter_id',$promoterId);
        };
        $total=$query()->count();
        $page=min($page,max(1,(int)ceil($total/20)));
        $rows=$query()->field('client_id,registered_at')->order('registered_at','desc')
            ->page($page,20)->select()->toArray();
        foreach ($rows as &$row) {
            $row['orders']=Db::name(Schema::name())->where('client_id',$row['client_id'])->where('promoter_id',$promoterId)->count();
        }
        unset($row);
        return ['invited'=>$rows,'page'=>$page,'page_size'=>20,'total'=>$total];
    }

    public static function saveRate(int $promoterId, ?int $new, ?int $renew): array
    {
        foreach ([$new,$renew] as $ratio) {
            if ($ratio!==null && ($ratio<0 || $ratio>100)) throw new \InvalidArgumentException('覆盖比例须为 0 至 100');
        }
        return Db::transaction(static function () use ($promoterId,$new,$renew) {
            if (!Db::name(Schema::name('promoter'))->where('id',$promoterId)->lock(true)->find()) {
                throw new \DomainException('推介人不存在');
            }
            Db::execute('INSERT INTO '.Schema::table('promoter_rate').' (promoter_id,new_ratio,renew_ratio,updated_at)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE new_ratio=VALUES(new_ratio),renew_ratio=VALUES(renew_ratio),updated_at=VALUES(updated_at)',
                [$promoterId,$new,$renew,time()]);
            return ['promoter_id'=>$promoterId,'new_ratio'=>$new,'renew_ratio'=>$renew];
        });
    }
}
