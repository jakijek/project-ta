from collections import Counter, defaultdict
from contextlib import asynccontextmanager
from secrets import compare_digest
from typing import Any

from fastapi import FastAPI, File, Form, Header, Request, UploadFile
from fastapi.responses import JSONResponse

from app.config import Settings, get_settings
from app.image_utils import InvalidImage, decode_image
from app.model_service import Detection, ModelService


def error_response(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": {"code": code, "message": message}})


def summarize(objects: list[Detection]) -> dict[str, Any]:
    if not objects:
        return {"dominant_class": "unknown", "dominant_confidence": None, "total_objects": 0, "counts": {}}

    counts = Counter(item.class_name for item in objects)
    confidences: dict[str, list[float]] = defaultdict(list)
    for item in objects:
        confidences[item.class_name].append(item.confidence)
    dominant = sorted(counts, key=lambda name: (-counts[name], -sum(confidences[name]) / len(confidences[name]), name))[0]
    return {
        "dominant_class": dominant,
        "dominant_confidence": round(sum(confidences[dominant]) / len(confidences[dominant]), 6),
        "total_objects": len(objects),
        "counts": dict(sorted(counts.items())),
    }


def create_app(model_service: ModelService | Any | None = None, internal_token: str | None = None) -> FastAPI:
    settings = get_settings()

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        if not hasattr(app.state, "model_service"):
            app.state.model_service = ModelService(settings)
        yield

    application = FastAPI(title="BananaSense AI Service", version="1.0.0", lifespan=lifespan)
    if model_service is not None:
        application.state.model_service = model_service
    token = settings.internal_api_token if internal_token is None else internal_token

    @application.exception_handler(InvalidImage)
    async def invalid_image_handler(_request: Request, _error: InvalidImage) -> JSONResponse:
        return error_response(422, "invalid_image", "Berkas gambar tidak valid.")

    @application.get("/health")
    async def health(request: Request) -> JSONResponse:
        service = request.app.state.model_service
        payload = {
            "status": "ready" if service.loaded else "unavailable",
            "model_loaded": service.loaded,
            "model_name": service.model_name,
            "model_task": service.model_task,
            "class_names": service.class_names,
        }
        return JSONResponse(status_code=200 if service.loaded else 503, content=payload)

    @application.post("/predict")
    async def predict(
        request: Request,
        image: UploadFile = File(...),
        confidence: float = Form(default=settings.inference_confidence, gt=0, le=1),
        request_id: str | None = Form(default=None, max_length=100),
        x_internal_token: str | None = Header(default=None),
    ) -> JSONResponse:
        if not token or not x_internal_token or not compare_digest(token, x_internal_token):
            return error_response(401, "invalid_internal_token", "Token layanan internal tidak sah.")
        service = request.app.state.model_service
        if not service.loaded:
            return error_response(503, "model_unavailable", "Model inferensi belum siap.")
        content = await image.read(settings.max_upload_mb * 1024 * 1024 + 1)
        decoded = decode_image(content, settings.max_upload_mb * 1024 * 1024, settings.max_image_pixels)
        result = service.predict(decoded, confidence)
        return JSONResponse(
            content={
                "request_id": request_id,
                "model": {"name": service.model_name, "task": service.model_task, "version": service.model_version},
                "image": {"width": decoded.width, "height": decoded.height},
                "summary": summarize(result.objects),
                "objects": [
                    {
                        "class_id": item.class_id,
                        "class_name": item.class_name,
                        "confidence": item.confidence,
                        "bbox": {"x1": item.x1, "y1": item.y1, "x2": item.x2, "y2": item.y2},
                    }
                    for item in result.objects
                ],
                "annotated_image": {"mime_type": "image/jpeg", "base64": result.annotated_jpeg} if result.annotated_jpeg else None,
                "inference_ms": result.inference_ms,
            }
        )

    return application


app = create_app()
