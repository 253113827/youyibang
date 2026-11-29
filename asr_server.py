#!/usr/bin/env python3
"""有医帮 本地 ASR 服务：OpenAI 兼容 /v1/audio/transcriptions（faster-whisper）
- ASR_MODEL 环境变量：模型规格（small/base/tiny，默认 small）
- ASR_PORT/ASR_HOST：监听地址
- 端点为同步 def（线程池执行），转写期间事件循环不阻塞；ASR_LOCK 保证同时只转一片，忙时丢弃
"""
import io
import os
import threading
import numpy as np
from fastapi import FastAPI, UploadFile, File, Form, HTTPException
from fastapi.responses import JSONResponse
import faster_whisper

# 繁→简转换：whisper 中文输出会混入繁体（实测「脹满」「飯後」），
# 病历要的是简体。opencc 不可用时跳过，不阻断服务。
try:
    from opencc import OpenCC
    _CC = OpenCC("t2s")
except Exception:
    _CC = None

MODEL_SIZE = os.environ.get("ASR_MODEL", "small")
# 中医门诊热词：给解码器做偏置，既提升专业词准确率，也把输出拉回简体
# （实测无热词时 base 会把「饭后加重」识成「飯後加種」繁体错字）。
# 可用 ASR_HOTWORDS 环境变量覆盖。
HOTWORDS = os.environ.get("ASR_HOTWORDS", (
    "患者诉 胃脘 胃脘胀满 胃脘痛 脘腹胀满 舌淡红 苔薄白 苔薄黄 脉弦 脉细 脉沉 主诉 现病史 既往史 过敏史 "
    "复诊 初诊 痛经 月经不调 头晕 头痛 咳嗽 咳痰 大便 小便 睡眠 纳差 乏力 口干 口苦 "
    "心悸 失眠 多梦 恶心 呕吐 腹胀 腹泻 便秘 盗汗 自汗 畏寒 手足冰凉 中药 处方 针灸 饭后加重"
))
app = FastAPI()
print(f"loading faster-whisper {MODEL_SIZE} ...", flush=True)
model = faster_whisper.WhisperModel(MODEL_SIZE, device="cpu", compute_type="int8")
print("model ready", flush=True)

ASR_LOCK = threading.Lock()

def _do_transcribe(data: bytes) -> str:
    try:
        import av
        container = av.open(io.BytesIO(data))
        stream = next(s for s in container.streams if s.type == "audio")
        resampler = av.AudioResampler(format="s16", layout="mono", rate=16000)
        pcm = []
        for frame in container.decode(stream):
            for rf in resampler.resample(frame):
                pcm.append(rf.to_ndarray())
        if not pcm:
            raise ValueError("no audio frames")
        audio_arr = np.concatenate([p.flatten() for p in pcm]).astype(np.float32) / 32768.0
    except Exception as e:
        magic = data[:16].hex()
        raise HTTPException(400, f"decode audio failed: {e} | size={len(data)} magic={magic}")
    # 幻觉/重复抑制（实测反馈：分片里会出现「中文门诊医患对话」这类引导语复述、
    # 「今天今天还好」这类片内重复，以及「谢谢观看」这类训练语料套话）：
    #  - 不设 initial_prompt：短片段会把引导语当内容复述（实测「问诊问诊问诊」）；
    #    language=zh 已足够约束语种与简体
    #  - temperature 固定 0：禁止回退采样，回退时更容易胡说
    #  - VAD 细粒度剪静音：底噪片段不参与解码
    segments, info = model.transcribe(audio_arr, language="zh", vad_filter=True,
                                      vad_parameters=dict(min_silence_duration_ms=500, speech_pad_ms=200),
                                      condition_on_previous_text=False,
                                      temperature=[0.0],
                                      no_speech_threshold=0.6,
                                      log_prob_threshold=-1.0,
                                      repetition_penalty=1.1,
                                      hotwords=HOTWORDS)
    text = "".join(s.text for s in segments).strip()
    if text and _CC is not None:
        try:
            text = _CC.convert(text)
        except Exception:
            pass
    return text

# 同步 def：FastAPI 自动放线程池，不阻塞事件循环
@app.post("/v1/audio/transcriptions")
def transcriptions(audio: UploadFile = File(...), model_name: str = Form("whisper-1")):
    data = audio.file.read()
    if not data:
        raise HTTPException(400, "empty audio")
    if not ASR_LOCK.acquire(blocking=False):
        # 上一片还在转写：丢弃本片（前端会继续送后续分片），避免堆积雪崩
        return JSONResponse({"text": "", "note": "busy"})
    try:
        text = _do_transcribe(data)
    finally:
        ASR_LOCK.release()
    return JSONResponse({"text": text})

@app.get("/v1/models")
def models():
    return {"object": "list", "data": [{"id": "whisper-1", "object": "model", "owned_by": "youyibang-local"}]}

if __name__ == "__main__":
    import uvicorn
    uvicorn.run(app, host=os.environ.get("ASR_HOST", "127.0.0.1"), port=int(os.environ.get("ASR_PORT", "8765")), log_level="warning")
