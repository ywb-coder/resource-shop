<?php
namespace app\common\model;

use think\Model;

/** 课程配套资料：素材包 / 手册等，挂在某节课下（lesson_id=0 表示课程通用） */
class VideoFile extends Model
{
    protected $name = 'video_file';
    protected $autoWriteTimestamp = 'int';
    protected $createTime = 'create_time';
    protected $updateTime = false;

    public function material(): \think\model\relation\BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }
}
