<?php
namespace app\admin\controller;

use app\admin\service\VideoUploadService;

/** 视频课：分片上传接口（供资料表单使用） */
class Video extends Base
{
    private VideoUploadService $service;

    public function __construct(\think\App $app)
    {
        parent::__construct($app);
        $this->service = new VideoUploadService();
    }

    /** POST /admin/video/init */
    public function init(): \think\Response
    {
        try {
            $this->service->gc(); // 顺手清掉 24 小时前没传完的残片
            $r = $this->service->init(
                (string) input('post.name', ''),
                (int) input('post.size'),
                (int) input('post.chunks')
            );
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
        return $this->success($r);
    }

    /** POST /admin/video/chunk */
    public function chunk(): \think\Response
    {
        $file = request()->file('file');
        if (!$file) {
            return $this->error('没有收到分片数据');
        }
        try {
            $r = $this->service->saveChunk((string) input('post.upload_id', ''), (int) input('post.index'), $file);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
        return $this->success($r);
    }

    /** POST /admin/video/finish */
    public function finish(): \think\Response
    {
        try {
            $r = $this->service->finish((string) input('post.upload_id', ''));
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage());
        }
        \app\common\service\LogService::record('视频课', '上传', '上传视频：' . $r['path'] . '（' . $r['duration'] . ' 秒）');
        return $this->success($r, '视频已就绪');
    }

    /** POST /admin/video/remove */
    public function remove(): \think\Response
    {
        $path = (string) input('post.path', '');
        if (!$this->service->remove($path)) {
            return $this->error('删除失败：文件不存在或路径不合法');
        }
        \app\common\service\LogService::record('视频课', '删除', '删除视频文件：' . $path);
        return $this->success();
    }

    // ---------- 课程课时管理 ----------

    /** GET /admin/video/course?material_id=  章节树 */
    public function course(): \think\Response
    {
        $materialId = (int) input('get.material_id');
        $material   = \app\common\model\Material::find($materialId);
        if (!$material || !\app\common\service\VideoService::isVideo($material)) {
            return $this->error('请选择一个视频课商品');
        }
        return $this->success([
            'chapters' => \app\common\service\VideoService::chaptersOf($material),
            'stat'     => \app\common\service\VideoService::courseStat($material),
            'files'    => $this->filesOf($materialId),
        ]);
    }

    /** POST /admin/video/lesson/save  新增或修改一节 */
    public function lessonSave(): \think\Response
    {
        $id = (int) input('post.id');
        $materialId = (int) input('post.material_id');
        $material = \app\common\model\Material::find($materialId);
        if (!$material || !\app\common\service\VideoService::isVideo($material)) {
            return $this->error('请选择一个视频课商品');
        }
        $title = trim((string) input('post.title', ''));
        if ($title === '') {
            return $this->error('请填写课时标题');
        }
        $videoPath = trim((string) input('post.video_path', ''));
        if ($videoPath !== '' && !str_starts_with($videoPath, 'protected/videos/')) {
            return $this->error('视频路径不合法');
        }

        $data = [
            'material_id'   => $materialId,
            'chapter_no'    => max(1, (int) input('post.chapter_no', 1)),
            'chapter_title' => mb_substr(trim((string) input('post.chapter_title', '')), 0, 100),
            'lesson_no'     => max(1, (int) input('post.lesson_no', 1)),
            'code'          => mb_substr(trim((string) input('post.code', '')), 0, 20),
            'title'         => mb_substr($title, 0, 200),
            'summary'       => mb_substr(trim((string) input('post.summary', '')), 0, 500),
            'video_path'    => $videoPath,
            'duration'      => max(0, (int) input('post.duration', 0)),
            'size'          => max(0, (int) input('post.size', 0)),
            'width'         => max(0, (int) input('post.width', 0)),
            'height'        => max(0, (int) input('post.height', 0)),
            'sort'          => (int) input('post.sort', 0),
            'status'        => (int) input('post.status', 1) === 1 ? 1 : 0,
        ];

        $lesson = $id > 0 ? \app\common\model\VideoLesson::where('material_id', $materialId)->find($id) : null;
        if ($lesson) {
            $lesson->save($data);
            \app\common\service\LogService::record('视频课', '编辑课时', "《{$material->title}》课时「{$title}」");
        } else {
            $data['create_time'] = time();
            \app\common\model\VideoLesson::create($data);
            \app\common\service\LogService::record('视频课', '新增课时', "《{$material->title}》新增课时「{$title}」");
        }
        return $this->success();
    }

    /** POST /admin/video/lesson/delete */
    public function lessonDelete(): \think\Response
    {
        $id = (int) input('post.id');
        $lesson = \app\common\model\VideoLesson::find($id);
        if (!$lesson) {
            return $this->error('课时不存在');
        }
        // 连文件一起删，别在磁盘上攒孤儿
        if ($lesson->video_path) {
            $this->service->remove((string) $lesson->video_path);
        }
        // 这一节的配套资料也一并清掉
        foreach (\app\common\model\VideoFile::where('material_id', (int) $lesson->material_id)
                     ->where('lesson_id', (int) $lesson->id)->select() as $vf) {
            $abs = \app\common\service\VideoService::absFilePathOf((string) $vf->path);
            if ($abs !== '') {
                @unlink($abs);
            }
            $vf->delete();
        }
        $lesson->delete();
        \app\common\service\LogService::record('视频课', '删除课时', '删除课时 ID ' . $id);
        return $this->success();
    }

    /**
     * POST /admin/video/import  批量导入/更新课时（按 code 对齐）
     * 给批量搬家、重新导入用，重复执行安全。
     */
    public function import(): \think\Response
    {
        $materialId = (int) input('post.material_id');
        $material   = \app\common\model\Material::find($materialId);
        if (!$material || !\app\common\service\VideoService::isVideo($material)) {
            return $this->error('请选择一个视频课商品');
        }
        $rows = (array) input('post.lessons/a', []);
        if (!$rows) {
            return $this->error('没有要导入的课时');
        }

        $added = $updated = 0;
        foreach ($rows as $i => $r) {
            $code = mb_substr(trim((string) ($r['code'] ?? '')), 0, 20);
            if ($code === '') {
                continue;
            }
            $data = [
                'material_id'   => $materialId,
                'chapter_no'    => max(1, (int) ($r['chapter_no'] ?? 1)),
                'chapter_title' => mb_substr(trim((string) ($r['chapter_title'] ?? '')), 0, 100),
                'lesson_no'     => max(1, (int) ($r['lesson_no'] ?? ($i + 1))),
                'code'          => $code,
                'title'         => mb_substr(trim((string) ($r['title'] ?? $code)), 0, 200),
                'summary'       => mb_substr(trim((string) ($r['summary'] ?? '')), 0, 500),
                'video_path'    => trim((string) ($r['video_path'] ?? '')),
                'duration'      => max(0, (int) ($r['duration'] ?? 0)),
                'size'          => max(0, (int) ($r['size'] ?? 0)),
                'width'         => max(0, (int) ($r['width'] ?? 0)),
                'height'        => max(0, (int) ($r['height'] ?? 0)),
                'sort'          => (int) ($r['sort'] ?? $i),
                'status'        => (int) ($r['status'] ?? 1) === 1 ? 1 : 0,
            ];
            if ($data['video_path'] !== '' && !str_starts_with($data['video_path'], 'protected/videos/')) {
                continue;
            }

            $exist = \app\common\model\VideoLesson::where('material_id', $materialId)->where('code', $code)->find();
            if ($exist) {
                // 没传新视频就保留原来的，避免误清空
                if ($data['video_path'] === '') {
                    unset($data['video_path'], $data['duration'], $data['size'], $data['width'], $data['height']);
                }
                $exist->save($data);
                $updated++;
            } else {
                $data['create_time'] = time();
                \app\common\model\VideoLesson::create($data);
                $added++;
            }
        }

        \app\common\service\LogService::record('视频课', '导入课时', "《{$material->title}》导入 {$added} 节，更新 {$updated} 节");
        return $this->success(['added' => $added, 'updated' => $updated]);
    }

    // ---------- 课程配套资料（素材包 / 手册） ----------

    /** 允许上传的资料格式 */
    private const FILE_EXT = [
        'zip', 'rar', '7z', 'tar', 'gz',
        'pdf', 'md', 'txt', 'csv',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'png', 'jpg', 'jpeg', 'webp', 'svg',
    ];

    /** 一门课的全部资料（含课程通用 lesson_id=0） */
    private function filesOf(int $materialId): array
    {
        $rows = \app\common\model\VideoFile::where('material_id', $materialId)
            ->order('lesson_id', 'asc')->order('sort', 'asc')->order('id', 'asc')
            ->select()->toArray();
        $out = [];
        foreach ($rows as $r) {
            $out[] = \app\common\service\VideoService::decorateFile($r);
        }
        return $out;
    }

    /**
     * POST /admin/video/file/upload
     * 字段：material_id, lesson_id（0=课程通用）, file, title（可选）
     */
    public function fileUpload(): \think\Response
    {
        $materialId = (int) input('post.material_id');
        $material   = \app\common\model\Material::find($materialId);
        if (!$material || !\app\common\service\VideoService::isVideo($material)) {
            return $this->error('请选择一门视频课');
        }

        $lessonId = max(0, (int) input('post.lesson_id'));
        $lesson   = null;
        if ($lessonId > 0) {
            $lesson = \app\common\model\VideoLesson::where('material_id', $materialId)->find($lessonId);
            if (!$lesson) {
                return $this->error('课时不存在');
            }
        }

        $file = request()->file('file');
        if (!$file) {
            return $this->error('没有收到文件');
        }
        $origin = (string) $file->getOriginalName();
        $ext    = strtolower((string) pathinfo($origin, PATHINFO_EXTENSION));
        if (!in_array($ext, self::FILE_EXT, true)) {
            return $this->error('不支持的格式：' . ($ext ?: '未知'));
        }
        if ($file->getSize() > 200 * 1024 * 1024) {
            return $this->error('单个资料不能超过 200MB');
        }

        $title = mb_substr(trim((string) input('post.title', '')), 0, 200);
        if ($title === '') {
            $title = mb_substr(pathinfo($origin, PATHINFO_FILENAME), 0, 200);
        }

        $relDir = 'protected/files/course';
        $absDir = root_path() . $relDir;
        if (!is_dir($absDir) && !mkdir($absDir, 0755, true)) {
            return $this->error('创建目录失败，请检查 protected/files 权限');
        }

        // 落盘文件名保持 ASCII，中文标题存在库里，下载时用 title 还原文件名
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) pathinfo($origin, PATHINFO_FILENAME));
        $base = trim((string) $base, '-. ');
        if ($base === '' || strlen($base) > 60) {
            $base = 'file';
        }
        $prefix = $lesson ? preg_replace('/[^A-Za-z0-9-]+/', '', (string) $lesson->code) : '';
        $name   = ($prefix ? $prefix . '-' : '') . $base . '-' . date('YmdHis') . '.' . $ext;

        try {
            $file->move($absDir, $name);
        } catch (\Throwable $e) {
            return $this->error('保存失败：' . $e->getMessage());
        }
        $abs = $absDir . '/' . $name;
        if (!is_file($abs)) {
            return $this->error('保存失败：文件没落盘');
        }
        @chmod($abs, 0644);

        \app\common\model\VideoFile::create([
            'material_id' => $materialId,
            'lesson_id'   => $lesson ? (int) $lesson->id : 0,
            'lesson_code' => $lesson ? (string) $lesson->code : '',
            'title'       => $title,
            'path'        => $relDir . '/' . $name,
            'ext'         => $ext,
            'size'        => (int) filesize($abs),
            'sort'        => 0,
            'status'      => 1,
            'create_time' => time(),
        ]);

        $where = $lesson ? "课时「{$lesson->title}」" : '课程通用资料';
        \app\common\service\LogService::record('视频课', '上传资料', "《{$material->title}》{$where}新增：{$title}");

        return $this->success(['title' => $title, 'size' => (int) filesize($abs)], '资料已上传');
    }

    /** POST /admin/video/file/delete  删一条资料（连文件一起删） */
    public function fileDelete(): \think\Response
    {
        $id = (int) input('post.id');
        $row = \app\common\model\VideoFile::find($id);
        if (!$row) {
            return $this->error('资料不存在');
        }
        $abs = \app\common\service\VideoService::absFilePathOf((string) $row->path);
        if ($abs !== '') {
            @unlink($abs);
        }
        $title = (string) $row->title;
        $row->delete();
        \app\common\service\LogService::record('视频课', '删除资料', '删除课程资料：' . $title);
        return $this->success();
    }
}
