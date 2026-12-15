import base64
import hashlib
import os
import time
from dataclasses import dataclass
from pathlib import Path

from PIL import Image

from app.config import SERVICE_ROOT, Settings


@dataclass(frozen=True)
class Detection:
    class_id: int
    class_name: str
    confidence: float
    x1: float
    y1: float
    x2: float
    y2: float


@dataclass(frozen=True)
class Prediction:
    objects: list[Detection]
    inference_ms: float
    annotated_jpeg: str | None


class ModelService:
    def __init__(self, settings: Settings) -> None:
        self.loaded = False
        self.error: str | None = None
        self.model_name = settings.model_path.name
        self.model_task: str | None = None
        self.class_names: dict[int, str] = {}
        self.model_version = self._version(settings.model_path)
        self._model = None
        self._device = settings.inference_device
        self._load(settings.model_path)

    @staticmethod
    def _version(path: Path) -> str:
        if not path.is_file():
            return "missing"
        return hashlib.sha256(path.read_bytes()).hexdigest()[:12]

    def _load(self, path: Path) -> None:
        try:
            config_directory = SERVICE_ROOT / ".ultralytics"
            config_directory.mkdir(exist_ok=True)
            os.environ["YOLO_CONFIG_DIR"] = str(config_directory)
            from ultralytics import YOLO

            self._model = YOLO(path)
            self.model_task = self._model.task
            if self.model_task != "detect":
                raise RuntimeError(f"Expected detect checkpoint, got {self.model_task!r}.")
            self.class_names = {int(key): str(value) for key, value in self._model.names.items()}
            self.loaded = True
        except Exception as exc:
            self.error = str(exc)

    def predict(self, image: Image.Image, confidence: float) -> Prediction:
        if not self.loaded or self._model is None:
            raise RuntimeError("Model is unavailable.")

        started = time.perf_counter()
        result = self._model.predict(image, conf=confidence, device=self._device, verbose=False)[0]
        objects = []
        if result.boxes is not None:
            for box in result.boxes:
                class_id = int(box.cls.item())
                x1, y1, x2, y2 = (float(value) for value in box.xyxy[0].tolist())
                objects.append(
                    Detection(
                        class_id=class_id,
                        class_name=self.class_names[class_id],
                        confidence=float(box.conf.item()),
                        x1=x1,
                        y1=y1,
                        x2=x2,
                        y2=y2,
                    )
                )
        annotated = Image.fromarray(result.plot()[:, :, ::-1])
        from io import BytesIO

        buffer = BytesIO()
        annotated.save(buffer, format="JPEG", quality=88)
        return Prediction(objects, round((time.perf_counter() - started) * 1000, 2), base64.b64encode(buffer.getvalue()).decode())
