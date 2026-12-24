<?php
namespace app\home\controller;

use app\common\service\SystemConfigService;
use app\home\service\MaterialService as MS;
use app\home\service\OrderService;
use app\home\service\UserService;

class Material extends Base
{
    public function list(): \think\Response
    {
        $service = new MS();
        $params  = array_merge([
            'q'           => '',
            'category_id' => '',
            'sort'        => '',
            'res_type'    => '',
            'page'        => 1,
        ], input('get.') ?: []);
        $page = max(1, (int) $params['page']);
        $result     = $service->getList($params, $page, 20);
        // 首屏那几条封面立即加载，其余保持懒加载
        foreach (array_slice(array_keys($result['list']), 0, 10) as $i) {
            $result['list'][$i]['eager'] = true;
        }
        $categories = $service->getCategories();
        $currentCat = null;
        if (!empty($params['category_id'])) {
            foreach ($categories as $c) {
                if ($c['id'] == $params['category_id']) { $currentCat = $c; break; }
            }
        }

        $title = '全部资源';
        if ($currentCat) $title = $currentCat['name'];
        if (!empty($params['q'])) $title = '"' . $params['q'] . '" 的搜索结果';
        $typeNames = ['skill' => 'Skill 技能', 'doc' => '资料文档', 'software' => '软件工具', 'test' => '心理测试题', 'course' => '视频课'];
        if (!empty($params['res_type']) && isset($typeNames[$params['res_type']])) {
            $title = $typeNames[$params['res_type']];
        }

        $counts = $service->categoryCounts();

        // 侧栏下方分组按资源类型联动：选了哪类就显示哪类的细分，没选则全部展开
        $activeRes = (string) ($params['res_type'] ?? '');
        if ($activeRes === '' && !empty($params['category_id'])) {
            $top = \app\common\service\CategoryTree::topId((int) $params['category_id']);
            $activeRes = [1 => 'skill', 2 => 'doc', 3 => 'test'][$top] ?? '';
        }

        return $this->view('material/list', [
            'result'     => $result,
            'params'     => $params,
            'typeNames'  => $typeNames,
            'currentCat' => $currentCat,
            'catCounts'  => $counts,
            'typeCounts' => $service->resTypeCounts(),
            'catNav'     => $service->categoryNav((int) $params['category_id'], $counts),
            'skillCats'  => $service->childrenWithCount(1, $counts),
            'testCats'   => $service->childrenWithCount(3, $counts),
            'docCats'    => $service->docTypeGroups(2, $counts),
            'activeRes'  => $activeRes,
            'seo_title'  => $title . ' - ' . SystemConfigService::get('site_name', '知集科技'),
            'searchKw'   => $params['q'] ?? '',
        ]);
    }

    public function detail(): \think\Response
    {
        $id       = (int) input('param.id');
        $service  = new MS();
        $material = $service->getDetail($id);
        if (!$material) {
            return response('资料不存在', 404);
        }

        $hasPurchased = false;
        if ($this->userId) {
            $hasPurchased = (new UserService())->hasPurchased($this->userId, $id);
        }

        $tagList = !empty($material['tags'])
            ? array_filter(array_map('trim', explode(',', $material['tags'])))
            : [];
        $related = $service->getRelated($id, $material['category_id'], 5);

        // 视频课：这门课是不是已经在这个账号下（卡密课没有订单，只能查授权表）
        $owned = false;
        if ($this->userId && (int) ($material['goods_type'] ?? 1) === \app\common\service\VideoService::GOODS_VIDEO) {
            $owned = (bool) \app\common\service\VideoService::grantFor(
                \app\common\model\Material::find($id),
                $this->userId
            );
        }

        // 视频课：详情页要展示「几章几节、总时长」，而不是文件格式
        // 注意 getDetail() 返回的是数组，不能直接传给只认模型的 isVideo()
        $courseStat = null;
        if ((int) ($material['goods_type'] ?? 1) === \app\common\service\VideoService::GOODS_VIDEO) {
            $stat = \app\common\service\VideoService::courseStat(\app\common\model\Material::find($id));
            if ($stat['lessons'] > 0) {
                $h = intdiv($stat['seconds'], 3600);
                $m = intdiv($stat['seconds'] % 3600, 60);
                $courseStat = $stat + [
                    'total_text' => $h > 0 ? sprintf('%d 小时 %d 分', $h, $m) : sprintf('%d 分钟', $m),
                ];
            }
        }

        $title = $material['seo_title'] ?: $material['title'];
        // 详情页文案随资源类型走：技能/资料/软件/测试/课程各有叫法，不能写死「技能」
        $resType = (string) ($material['res_type'] ?? '');
        if ((int) ($material['goods_type'] ?? 1) === \app\common\service\VideoService::GOODS_VIDEO) {
            $resType = 'course';
        }
        $labels = [
            'skill'    => ['desc' => '功能说明', 'about' => '这个技能能做什么', 'related' => '同类技能'],
            'doc'      => ['desc' => '资料说明', 'about' => '这份资料是什么',   'related' => '同类资料'],
            'software' => ['desc' => '软件说明', 'about' => '这个软件能做什么', 'related' => '同类软件'],
            'test'     => ['desc' => '测试说明', 'about' => '这个测试测什么',   'related' => '同类测试'],
            'course'   => ['desc' => '课程说明', 'about' => '这门课讲什么',     'related' => '相关推荐'],
        ];
        $labels = $labels[$resType] ?? $labels['doc'];

        return $this->view('material/detail', [
            'material'     => $material,
            'labels'       => $labels,
            'hasPreview'   => (function () use ($material) {
                $fmt = strtolower((string) ($material['file_format'] ?? ''));
                if ($fmt === 'docx') return true;
                if ($fmt !== 'pptx') return false;
                $hex = pathinfo((string) ($material['file_path'] ?? ''), PATHINFO_FILENAME);
                return $hex !== '' && count(glob(root_path() . 'protected/previews/' . $hex . '/slide_*.png')) > 0;
            })(),
            'tagList'      => $tagList,
            'related'      => $related,
            'hasPurchased' => $hasPurchased,
            'owned'        => $owned,
            'courseStat'   => $courseStat,
            'coursePrice'  => \app\common\service\VideoService::priceOf($id),
            'hideTabbar'   => true, // 详情页手机端有自己的吸底购买栏
            // 卡密商品显示库存，普通资料用不到
            'cardStock'    => (int) ($material['goods_type'] ?? 1) === \app\common\service\CardKeyService::GOODS_CARD
                ? \app\common\service\CardKeyService::stock($id) : 0,
            'seo_title'    => $title,
            'seo_keywords' => $material['seo_keywords'] ?: $material['tags'],
            'seo_description' => $material['seo_description'] ?: $material['summary'],
            'seo_canonical'   => request()->domain() . '/detail/' . $id,
        ]);
    }

    /**
     * 在线预览页：用前端库在浏览器里直接渲染 docx/pptx 原文件（不转 PDF、不占服务器）。
     * 付费资料只允许已购买者预览，免费资料公开预览。
     */
    public function preview(): \think\Response
    {
        $id       = (int) input('param.id');
        $material = (new MS())->getDetail($id);
        if (!$material) {
            return response('资料不存在', 404);
        }
        $fmt = strtolower((string) ($material['file_format'] ?? ''));
        if (!in_array($fmt, ['docx', 'pptx'], true)) {
            return response('该资料暂不支持在线预览，请下载后查看', 404);
        }
        if ((float) $material['price'] > 0 && !(new UserService())->hasPurchased($this->userId, $id)) {
            return response('付费资料购买后即可在线预览', 403);
        }

        $title = htmlspecialchars((string) $material['title'], ENT_QUOTES);
        $embed = (int) input('param.embed') === 1; // 内嵌在详情页弹窗里：不渲染自己的标题栏
        $fileUrl = '/material/preview-file?id=' . $id;
        $jq = '<script src="/static/lib/preview/jquery.min.js"></script>';
        if ($fmt === 'pptx') {
            // 模板的版式设计在母版里，JS 渲染器不画母版；直接用真实放映图（幻灯片 PNG）展示
            $hex   = pathinfo((string) ($material['file_path'] ?? ''), PATHINFO_FILENAME);
            $dir   = root_path() . 'protected/previews/' . $hex;
            $imgs  = [];
            if (is_dir($dir)) {
                foreach (glob($dir . '/slide_*.png') as $f) {
                    $imgs[] = '/material/preview-slide?hex=' . rawurlencode($hex) . '&f=' . rawurlencode(basename($f));
                }
                sort($imgs);
            }
            if (!$imgs) {
                return response('该资料暂无在线预览，请下载后查看', 404);
            }
            $libs = '';
            $slidesHtml = '';
            foreach ($imgs as $k => $u) {
                $slidesHtml .= '<div class="pg"><img loading="lazy" src="' . $u . '" alt="第 ' . ($k + 1) . ' 页"></div>';
            }
            $init = "document.getElementById('status').style.display='none';";
        } else {
            $slidesHtml = '';
            $libs = $jq . '<script src="/static/lib/preview/jszip.min.js"></script>'
                . '<script src="/static/lib/preview/docx-preview.min.js"></script>';
            $init = "$(function(){ fetch('" . $fileUrl . "').then(function(r){ if(!r.ok) throw new Error('HTTP ' + r.status); return r.arrayBuffer(); })"
                . ".then(function(buf){ return docx.renderAsync(buf, document.getElementById('viewer'), null, { inWrapper: true, breakPages: true, ignoreWidth: false, ignoreHeight: false, renderHeaders: true, renderFooters: true, renderFootnotes: true }); })"
                . ".then(function(){ $('#status').hide(); })"
                . ".catch(function(e){ $('#status').show().text('渲染失败：' + (e && e.message || e)); }); });";
        }

        $debug = '<script>window.onerror=function(m,src,l,c){var s=document.getElementById("status");s.style.display="block";s.textContent="JS 错误："+m+" ("+l+":"+c+")";};window.addEventListener("unhandledrejection",function(e){var s=document.getElementById("status");s.style.display="block";s.textContent="JS 错误："+(e.reason&&e.reason.message||e.reason);});</script>';
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
              . '<meta name="viewport" content="width=device-width,initial-scale=1">'
              . '<title>在线预览 · ' . $title . '</title>'
              . '<style>body{margin:0;background:#eef1f6;font:14px/1.6 -apple-system,"Microsoft YaHei",sans-serif}'
              . '#top{position:sticky;top:0;z-index:5;display:flex;justify-content:space-between;align-items:center;gap:12px;'
              . 'background:#fff;border-bottom:1px solid #e2e7f0;padding:10px 16px}'
              . '#top b{font-size:14px;color:#1c2440;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
              . '#top a{flex-shrink:0;text-decoration:none;color:#3b6fe0;font-size:13px;border:1px solid #c9d6f2;'
              . 'border-radius:8px;padding:6px 14px}'
              . '#status{padding:40px;text-align:center;color:#7a8699}'
              . '#wrap{padding:16px}#viewer{max-width:980px;margin:0 auto}'
              . '#viewer .slide{margin:0 auto 20px;box-shadow:0 6px 24px rgba(20,30,60,.12);background:#fff}'. '#pgwrap{max-width:980px;margin:0 auto}.pg{margin:0 0 18px;box-shadow:0 6px 24px rgba(20,30,60,.14);border-radius:6px;overflow:hidden;background:#fff}.pg img{display:block;width:100%;height:auto}'
              . '</style></head><body>'
              . ($embed ? '' : '<div id="top"><b>在线预览 · ' . $title . '</b><a href="javascript:window.close()">关闭</a></div>')
              . '<div id="wrap"><div id="status">正在加载预览…</div><div id="viewer"></div>' . $slidesHtml . '</div>'
              . $debug . $libs . '<script>' . $init . '</script></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** 幻灯片预览图（PPT 模板逐页渲染图） */
    public function previewSlide(): \think\Response
    {
        $hex = (string) input('get.hex');
        $f   = (string) input('get.f');
        if (!preg_match('/^[a-f0-9]{32}$/', $hex) || !preg_match('/^slide_\d{2}\.png$/', $f)) {
            return response('参数错误', 400);
        }
        $abs = root_path() . 'protected/previews/' . $hex . '/' . $f;
        if (!is_file($abs)) {
            return response('图片不存在', 404);
        }
        return response(file_get_contents($abs), 200, [
            'Content-Type'  => 'image/png',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** 预览用的原文件字节流（付费资料需已购买） */
    public function previewFile(): \think\Response
    {
        $id       = (int) input('param.id');
        $material = (new MS())->getDetail($id);
        if (!$material) {
            return response('资料不存在', 404);
        }
        if ((float) $material['price'] > 0 && !(new UserService())->hasPurchased($this->userId, $id)) {
            return response('付费资料请购买后查看', 403);
        }
        $abs = root_path() . (string) $material['file_path'];
        if ($material['file_path'] === '' || !is_file($abs)) {
            return response('文件不存在', 404);
        }
        $name = preg_replace('/[^\w\.\-\x{4e00}-\x{9fa5}]+/u', '_', (string) ($material['file_name'] ?: 'preview'));
        return response(file_get_contents($abs), 200, [
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . $name . '"',
            'Cache-Control'       => 'private, max-age=3600',
        ]);
    }

    public function buy(): \think\Response
    {
        $this->requireLogin();
        // material_id 单买；material_ids 购物车合并下单
        $ids = input('post.material_ids');
        $ids = is_array($ids) ? $ids : array_filter([(int) input('post.material_id')]);

        try {
            $order = (new OrderService())->createMulti($this->userId, $ids);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }

        // 免费资料直接完成
        if ($order['amount'] == 0) {
            (new OrderService())->completeFree($order['order_no'], $this->userId);
            return $this->success([
                'free'     => true,
                'order_id' => (int) $order['id'],
                'order_no' => $order['order_no'],
                'skipped'  => $order['skipped'] ?? [],
            ]);
        }

        return $this->success([
            'order_id' => (int) $order['id'],
            'order_no' => $order['order_no'],
            'amount'   => $order['amount'],
            'skipped'  => $order['skipped'] ?? [],
        ]);
    }
}
