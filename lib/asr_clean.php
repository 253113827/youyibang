<?php
/* 有医帮 · ASR 转写文本清洗
 *
 * 目的：消除分片转写里反复出现的「不相关文字」。实测来源有三类：
 *   1) initial_prompt 泄漏 —— faster-whisper 会把引导语当内容复述，输出
 *      「中文门诊医患对话」「对话简体中文门诊医患对话」等尾巴；
 *   2) 分片边界幻觉 —— 2s 独立分片缺少上下文，base 模型在弱语音片会吐
 *      「谢谢观看」「字幕由…提供」这类训练语料里的套话；
 *   3) 纯语气词片 —— 只有「嗯」「啊」的片段，对病历无信息量。
 *
 * 分片（strict=true）走全量清洗；整段精转（strict=false）只做保守清洗，
 * 避免误删真实内容。
 *
 * 注意：一律用 preg_replace 处理首尾标点，不能用 trim($t, "，。")——
 * trim 按字节剥离，中文标点会切坏 UTF-8 汉字。
 */

/** 引导语片段（从长到短，先删长的防止残留半截） */
function asr_prompt_frags(): array
{
    return [
        '以下是普通话简体中文门诊医患对话',
        '以下是普通话简体中文医患对话',
        '对话简体中文门诊医患对话',
        '普通话简体中文门诊医患对话',
        '简体中文门诊医患对话',
        '普通话门诊医患对话',
        '中文门诊医患对话',
        '门诊医患对话',
        '医患对话',
    ];
}

/** 训练语料套话（整片命中即丢弃；仅分片使用） */
function asr_hallucinations(): array
{
    return [
        '谢谢观看', '谢谢大家', '感谢观看', '感谢收听', '谢谢收听',
        '请不吝点赞', '请点赞', '订阅转发', '订阅', '转发', '打赏',
        '字幕由', '字幕提供', '明镜与点点', '栏目',
        'amara.org', 'subtitles by', 'thanks for watching', 'thank you for watching',
    ];
}

/** 纯语气词（清洗后仅剩这些且长度 <= 2 视为无信息） */
function asr_fillers(): array
{
    return ['嗯', '啊', '哦', '呃', '唉', '哎', '嗯嗯', '啊啊'];
}

/** 引导语删除后可能残留的残片 */
function asr_prompt_debris(): array
{
    return ['对话', '门诊', '问诊', '医患'];
}

/** 去掉首尾标点/空白（正则版，安全处理中文标点） */
function asr_trim_punct(string $t): string
{
    $t = preg_replace('/^[\s，,、。.．:：;；!！?？…·\-—|]+/u', '', $t);
    $t = preg_replace('/[\s，,、。.．:：;；!！?？…·\-—|]+$/u', '', $t);
    return is_string($t) ? $t : '';
}

/**
 * @param string $t      原始转写
 * @param bool   $strict 分片模式（true）或整段模式（false）
 */
function asr_clean(string $t, bool $strict = true): string
{
    $t = trim($t);
    if ($t === '') return '';

    /* 1. 引导语泄漏：模型复述都出现在句末或整片 */
    foreach (asr_prompt_frags() as $frag) {
        $re = '/[，,、。.．\s]*' . preg_quote($frag, '/') . '[，,、。.．\s]*$/u';
        $new = preg_replace($re, '', $t);
        if (is_string($new) && $new !== $t) {
            $t = $new;
            if ($t === '') return '';
        }
        if (mb_strpos($t, $frag) === 0) {
            $t = mb_substr($t, mb_strlen($frag));
            $t = asr_trim_punct($t);
            if ($t === '') return '';
        }
    }
    /* 引导语删完后可能只剩「对话」「门诊」这类残片 */
    if (mb_strlen($t) <= 2 && in_array($t, asr_prompt_debris(), true)) return '';

    /* 2. 分片模式：整片只由引导语词反复构成（实测「问诊问诊问诊」）→ 丢弃 */
    if ($strict) {
        $resid = preg_replace('/(门诊|问诊|医患|对话)+/u', '', $t);
        $resid = is_string($resid) ? preg_replace('/[\s，,、。.．]+/u', '', $resid) : '';
        if ($resid === '') return '';
    }

    /* 3. 训练语料套话：分片模式下整片命中直接丢弃 */
    if ($strict) {
        $probe = preg_replace('/[\s，,。.．、！!？?…·\-—|]+/u', '', mb_strtolower($t));
        if (!is_string($probe)) $probe = '';
        foreach (asr_hallucinations() as $h) {
            if ($probe === $h) return '';
        }
        /* 套话夹在句中（占整片比例很高时）也丢弃该句 */
        foreach (asr_hallucinations() as $h) {
            if ($h === '订阅' || $h === '转发' || $h === '打赏') continue; /* 短词易误伤 */
            $pos = mb_strpos($t, $h);
            if ($pos !== false && mb_strlen($t) <= mb_strlen($h) + 8) {
                $t = str_replace($h, '', $t);
                $t = asr_trim_punct($t);
                if ($t === '') return '';
            }
        }
    }

    /* 3. 纯语气词 */
    $bare = preg_replace('/[\s，,。.．、！!？?…]+/u', '', $t);
    if (!is_string($bare)) $bare = '';
    if ($bare !== '' && mb_strlen($bare) <= 2 && in_array($bare, asr_fillers(), true)) return '';

    /* 4. 标点/空白归一：连续标点压成一个，去掉悬空标点 */
    $t = preg_replace('/[，,]{2,}/u', '，', $t);
    $t = preg_replace('/[。.．]{2,}/u', '。', $t);
    $t = preg_replace('/[，,]\s*[。.．]/u', '。', $t);
    $t = preg_replace('/\s{2,}/u', ' ', $t);
    if (!is_string($t)) return '';
    $t = asr_trim_punct($t);

    /* 5. 清洗后只剩标点 */
    $left = preg_replace('/[\s，,。.．、！!？?…]+/u', '', $t);
    if (!is_string($left) || $left === '') return '';

    return $t;
}
