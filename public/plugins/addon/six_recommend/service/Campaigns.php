<?php
namespace addon\six_recommend\service;

use think\facade\Db;

/** Channel campaigns, manual bonus records and protected leads. No commission ledger writes. */
final class Campaigns
{
    public static function tables(): array
    {
        return [
            'campaign' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, title varchar(120) NOT NULL, description text NOT NULL, target_count int unsigned NOT NULL, bonus_amount decimal(18,2) NOT NULL, starts_at int unsigned NOT NULL, ends_at int unsigned NOT NULL, status varchar(16) NOT NULL, created_at int unsigned NOT NULL, updated_at int unsigned NOT NULL, KEY visible(status,starts_at,ends_at)',
            'campaign_application' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, campaign_id bigint unsigned NOT NULL, client_id int unsigned NOT NULL, evidence varchar(500) NOT NULL, achieved_count int unsigned NOT NULL, status varchar(16) NOT NULL, review_note varchar(500) NOT NULL DEFAULT \'\', reviewer_id int unsigned NOT NULL DEFAULT 0, reviewed_at int unsigned NOT NULL DEFAULT 0, payout_ref varchar(120) NULL, paid_by int unsigned NOT NULL DEFAULT 0, paid_at int unsigned NOT NULL DEFAULT 0, created_at int unsigned NOT NULL, updated_at int unsigned NOT NULL, UNIQUE KEY one_application(campaign_id,client_id), UNIQUE KEY payout_reference(payout_ref), KEY review_queue(status,id)',
            'campaign_lead' => 'id bigint unsigned AUTO_INCREMENT PRIMARY KEY, client_id int unsigned NOT NULL, kind varchar(12) NOT NULL, masked_contact varchar(120) NOT NULL, contact_digest char(64) NOT NULL, customer_name varchar(120) NOT NULL DEFAULT \'\', note varchar(500) NOT NULL DEFAULT \'\', status varchar(16) NOT NULL, protection_days smallint unsigned NOT NULL, protected_until int unsigned NOT NULL DEFAULT 0, reviewer_id int unsigned NOT NULL DEFAULT 0, review_note varchar(500) NOT NULL DEFAULT \'\', reviewed_at int unsigned NOT NULL DEFAULT 0, created_at int unsigned NOT NULL, updated_at int unsigned NOT NULL, KEY conflict(contact_digest,status,protected_until), KEY owner(client_id,id), KEY review_queue(status,id)',
        ];
    }

    private static function table(string $suffix): string { return Schema::table($suffix); }
    private static function value(array $in, string $key, int $max): string
    {
        $v=trim((string)($in[$key]??''));
        if ($v==='' || mb_strlen($v)>$max) throw new \InvalidArgumentException($key.' 必填且不能超过 '.$max.' 字');
        return $v;
    }
    private static function id(array $in, string $key): int
    {
        $v=filter_var($in[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($v===false) throw new \InvalidArgumentException($key.' 无效');
        return (int)$v;
    }
    private static function amount(array $in, string $key): string
    {
        $v=trim((string)($in[$key]??''));
        if (!preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D',$v)) throw new \InvalidArgumentException($key.' 金额无效');
        return number_format((float)$v,2,'.','');
    }
    private static function row(string $table, int $id, bool $lock=false): ?array
    {
        $q=Db::name(Schema::name($table))->where('id',$id);
        return $lock ? $q->lock(true)->find() : $q->find();
    }
    private static function canApply(array $task): bool
    {
        $now=time(); return $task['status']==='active' && (int)$task['starts_at']<=$now && (int)$task['ends_at']>=$now;
    }
    private static function normalized(string $kind, string $contact): string
    {
        $v=trim($contact);
        if ($kind==='email') {
            $v=mb_strtolower($v);
            if (strlen($v)>254 || !filter_var($v,FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('邮箱无效');
            return $v;
        }
        if ($kind==='phone') {
            $v=preg_replace('/[\s()\-]/','',$v);
            if (!preg_match('/^\+?[0-9]{7,20}$/D',$v)) throw new \InvalidArgumentException('电话无效');
            return $v;
        }
        throw new \InvalidArgumentException('报备类型无效');
    }
    private static function mask(string $kind, string $v): string
    {
        if ($kind==='email') { [$local,$domain]=explode('@',$v,2); return mb_substr($local,0,1).'***@'.$domain; }
        return mb_substr($v,0,3).'****'.mb_substr($v,-2);
    }
    private static function secret(): string
    {
        $table=self::table('setting');
        Db::execute('INSERT IGNORE INTO '.$table.' (k,v) VALUES (?,?)',['campaign_lead_hmac_secret',bin2hex(random_bytes(32))]);
        $row=Db::name(Schema::name('setting'))->where('k','campaign_lead_hmac_secret')->lock(true)->find();
        if (!$row || strlen((string)$row['v'])!==64) throw new \RuntimeException('报备摘要密钥不可用');
        return hex2bin($row['v']);
    }
    public static function handle(int $clientId, int $adminId, array $input): array
    {
        if (($clientId>0)==($adminId>0)) throw new \DomainException('身份无效');
        $admin=$adminId>0; $op=(string)($input['op']??'list');
        if ($op==='list') return self::listing($clientId,$admin);
        if ($op==='campaign_save' && $admin) {
            $title=self::value($input,'title',120); $description=self::value($input,'description',2000);
            $target=self::id($input,'target_count'); $bonus=self::amount($input,'bonus_amount');
            $start=self::id($input,'starts_at'); $end=self::id($input,'ends_at');
            if ($end<=$start || $target>1000000) throw new \InvalidArgumentException('任务目标或时间范围无效');
            $status=(string)($input['status']??'draft');
            if (!in_array($status,['draft','active','closed'],true)) throw new \InvalidArgumentException('任务状态无效');
            $id=(int)($input['id']??0); $now=time();
            return Db::transaction(static function () use ($id,$title,$description,$target,$bonus,$start,$end,$status,$now) {
                $data=['title'=>$title,'description'=>$description,'target_count'=>$target,'bonus_amount'=>$bonus,'starts_at'=>$start,'ends_at'=>$end,'status'=>$status,'updated_at'=>$now];
                if ($id>0) {
                    if (!self::row('campaign',$id,true)) throw new \DomainException('任务不存在');
                    if (Db::name(Schema::name('campaign_application'))->where('campaign_id',$id)->count()) {
                        $old=self::row('campaign',$id);
                        foreach (['target_count','bonus_amount','starts_at','ends_at'] as $fixed) if ((string)$old[$fixed] !== (string)$data[$fixed]) throw new \DomainException('已有申请，任务目标、奖金和时间不可修改');
                    }
                    Db::name(Schema::name('campaign'))->where('id',$id)->update($data);
                } else { $data['created_at']=$now; $id=Db::name(Schema::name('campaign'))->insertGetId($data); }
                return ['id'=>$id];
            });
        }
        if ($op==='campaign_apply' && !$admin) {
            $id=self::id($input,'campaign_id'); $count=self::id($input,'achieved_count'); $evidence=self::value($input,'evidence',500);
            return Db::transaction(static function () use ($id,$clientId,$count,$evidence) {
                $task=self::row('campaign',$id,true);
                if (!$task || !self::canApply($task)) throw new \DomainException('任务未开放申请');
                if ($count<(int)$task['target_count']) throw new \DomainException('尚未达到任务目标');
                $existing=Db::name(Schema::name('campaign_application'))->where('campaign_id',$id)->where('client_id',$clientId)->lock(true)->find();
                if ($existing) throw new \DomainException('该任务已申请，不能重复提交');
                $now=time(); $application=Db::name(Schema::name('campaign_application'))->insertGetId(['campaign_id'=>$id,'client_id'=>$clientId,'evidence'=>$evidence,'achieved_count'=>$count,'status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
                return ['id'=>$application,'status'=>'pending'];
            });
        }
        if ($op==='campaign_review' && $admin) {
            $id=self::id($input,'id'); $decision=(string)($input['decision']??'');
            if (!in_array($decision,['approved','rejected'],true)) throw new \InvalidArgumentException('审核结果无效');
            $note=trim((string)($input['note']??''));
            if (mb_strlen($note)>500 || ($decision==='rejected' && $note==='')) throw new \InvalidArgumentException('审核备注无效');
            return Db::transaction(static function () use ($id,$decision,$note,$adminId) {
                $row=self::row('campaign_application',$id,true);
                if (!$row || $row['status']!=='pending') throw new \DomainException('申请已处理或不存在');
                Db::name(Schema::name('campaign_application'))->where('id',$id)->update(['status'=>$decision,'review_note'=>$note,'reviewer_id'=>$adminId,'reviewed_at'=>time(),'updated_at'=>time()]);
                return ['id'=>$id,'status'=>$decision];
            });
        }
        if ($op==='campaign_paid' && $admin) {
            $id=self::id($input,'id'); $ref=self::value($input,'payout_ref',120);
            return Db::transaction(static function () use ($id,$ref,$adminId) {
                $row=self::row('campaign_application',$id,true);
                if (!$row || $row['status']!=='approved') throw new \DomainException('仅可登记已审核且未登记的线下奖金');
                if (Db::name(Schema::name('campaign_application'))->where('payout_ref',$ref)->find()) throw new \DomainException('该线下付款凭据已登记');
                Db::name(Schema::name('campaign_application'))->where('id',$id)->update(['status'=>'paid','payout_ref'=>$ref,'paid_by'=>$adminId,'paid_at'=>time(),'updated_at'=>time()]);
                return ['id'=>$id,'status'=>'paid','payout_ref'=>$ref];
            });
        }
        if ($op==='lead_submit' && !$admin) {
            $kind=(string)($input['kind']??''); $contact=self::normalized($kind,self::value($input,'contact',254));
            $name=trim((string)($input['customer_name']??'')); $note=trim((string)($input['note']??''));
            if (mb_strlen($name)>120 || mb_strlen($note)>500) throw new \InvalidArgumentException('客户名称或备注过长');
            return Db::transaction(static function () use ($kind,$contact,$name,$note,$clientId) {
                $digest=hash_hmac('sha256',$kind.':'.$contact,self::secret()); $now=time();
                $conflict=Db::name(Schema::name('campaign_lead'))->where('contact_digest',$digest)->where(function ($q) use ($now) { $q->where('status','pending')->whereOr(function ($p) use ($now) { $p->where('status','approved')->where('protected_until','>',$now); }); })->lock(true)->find();
                if ($conflict) throw new \DomainException('该客户已有报备或处于保护期');
                $id=Db::name(Schema::name('campaign_lead'))->insertGetId(['client_id'=>$clientId,'kind'=>$kind,'masked_contact'=>self::mask($kind,$contact),'contact_digest'=>$digest,'customer_name'=>$name,'note'=>$note,'status'=>'pending','protection_days'=>0,'created_at'=>$now,'updated_at'=>$now]);
                return ['id'=>$id,'status'=>'pending'];
            });
        }
        if ($op==='lead_review' && $admin) {
            $id=self::id($input,'id'); $decision=(string)($input['decision']??''); $note=trim((string)($input['note']??''));
            if (!in_array($decision,['approved','rejected'],true) || mb_strlen($note)>500 || ($decision==='rejected' && $note==='')) throw new \InvalidArgumentException('审核结果或备注无效');
            $days=$decision==='approved' ? self::id($input,'protection_days') : 0;
            if ($days>365) throw new \InvalidArgumentException('保护期不能超过365天');
            return Db::transaction(static function () use ($id,$decision,$note,$days,$adminId) {
                $row=self::row('campaign_lead',$id,true); if (!$row || $row['status']!=='pending') throw new \DomainException('报备已处理或不存在');
                $now=time();
                if ($decision==='approved') {
                    $conflict=Db::name(Schema::name('campaign_lead'))->where('contact_digest',$row['contact_digest'])->where('id','<>',$id)->where('status','approved')->where('protected_until','>',$now)->find();
                    if ($conflict) throw new \DomainException('该客户已有有效保护期');
                }
                Db::name(Schema::name('campaign_lead'))->where('id',$id)->update(['status'=>$decision,'reviewer_id'=>$adminId,'review_note'=>$note,'protection_days'=>$days,'protected_until'=>$days ? $now+$days*86400 : 0,'reviewed_at'=>$now,'updated_at'=>$now]);
                return ['id'=>$id,'status'=>$decision];
            });
        }
        throw new \DomainException('操作不存在或权限不足');
    }
    private static function listing(int $clientId, bool $admin): array
    {
        $now=time();
        $campaigns=Db::name(Schema::name('campaign'));
        if (!$admin) $campaigns->where('status','active')->where('starts_at','<=',$now)->where('ends_at','>=',$now);
        $tasks=$campaigns->order('id','desc')->limit(100)->select()->toArray();
        $app=Db::name(Schema::name('campaign_application'));
        $lead=Db::name(Schema::name('campaign_lead'));
        if (!$admin) { $app->where('client_id',$clientId); $lead->where('client_id',$clientId); }
        $applications=$app->order('id','desc')->limit(100)->select()->toArray();
        $titles=[];
        foreach ($applications as &$application) {
            $campaignId=(int)$application['campaign_id'];
            if (!array_key_exists($campaignId,$titles)) {
                $campaign=Db::name(Schema::name('campaign'))->where('id',$campaignId)->field('title,bonus_amount')->find();
                $titles[$campaignId]=$campaign ?: ['title'=>'已移除任务','bonus_amount'=>'0.00'];
            }
            if (!$admin) unset($application['reviewer_id'],$application['paid_by'],$application['payout_ref']);
            $application['campaign_title']=$titles[$campaignId]['title'];
            $application['bonus_amount']=$titles[$campaignId]['bonus_amount'];
        }
        unset($application);
        $leads=$lead->field('id,client_id,kind,masked_contact,customer_name,note,status,protection_days,protected_until,reviewer_id,review_note,reviewed_at,created_at')->order('id','desc')->limit(100)->select()->toArray();
        if (!$admin) foreach ($leads as $idx=>$leadRow) unset($leads[$idx]['reviewer_id']);
        $alerts=[];
        if ($admin) {
            $pendingApps=Db::name(Schema::name('campaign_application'))->where('status','pending')->count();
            $pendingLeads=Db::name(Schema::name('campaign_lead'))->where('status','pending')->count();
            $ending=Db::name(Schema::name('campaign'))->where('status','active')->where('ends_at','>=',$now)->where('ends_at','<=',$now+3*86400)->count();
            $overdue=Db::name(Schema::name('campaign_application'))->where('status','pending')->where('created_at','<',$now-2*86400)->count();
            $unpaid=Db::name(Schema::name('campaign_application'))->where('status','approved')->where('reviewed_at','<',$now-7*86400)->count();
            foreach ([['pending_applications',$pendingApps,'待审核任务申请'],['pending_leads',$pendingLeads,'待审核客户报备'],['ending_campaigns',$ending,'三日内结束的推广任务'],['overdue_reviews',$overdue,'超过两日未审核的任务申请'],['unpaid_bonus',$unpaid,'超过七日未登记线下付款的奖金']] as [$code,$count,$label]) if ($count>0) $alerts[]=['code'=>$code,'count'=>$count,'label'=>$label];
        } else {
            $expiring=Db::name(Schema::name('campaign_lead'))->where('client_id',$clientId)->where('status','approved')->where('protected_until','>=',$now)->where('protected_until','<=',$now+7*86400)->count();
            if ($expiring>0) $alerts[]=['code'=>'expiring_leads','count'=>$expiring,'label'=>'七日内到期的客户保护'];
        }
        return ['campaigns'=>$tasks,'applications'=>$applications,'leads'=>$leads,'alerts'=>$alerts,'now'=>$now];
    }
}
