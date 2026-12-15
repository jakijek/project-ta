from io import BytesIO

from fastapi.testclient import TestClient
from PIL import Image

from app.main import create_app
from app.model_service import Detection, Prediction


class FakeModelService:
    loaded = True
    error = None
    model_name = "weights.pt"
    model_task = "detect"
    class_names = {0: "ripe", 1: "rotten"}
    model_version = "abc123def456"

    def predict(self, image: Image.Image, confidence: float) -> Prediction:
        return Prediction(
            objects=[
                Detection(0, "ripe", 0.8, 1, 2, 20, 30),
                Detection(1, "rotten", 0.9, 5, 6, 25, 35),
                Detection(0, "ripe", 0.6, 2, 3, 22, 32),
            ],
            inference_ms=12.5,
            annotated_jpeg=None,
        )


def jpeg_bytes() -> bytes:
    image = Image.new("RGB", (32, 48), "yellow")
    output = BytesIO()
    image.save(output, format="JPEG")
    return output.getvalue()


def client(service: FakeModelService | None = None) -> TestClient:
    return TestClient(create_app(model_service=service or FakeModelService(), internal_token="secret"))


def test_health_reports_loaded_model_metadata() -> None:
    response = client().get("/health")

    assert response.status_code == 200
    assert response.json() == {
        "status": "ready",
        "model_loaded": True,
        "model_name": "weights.pt",
        "model_task": "detect",
        "class_names": {"0": "ripe", "1": "rotten"},
    }


def test_predict_requires_internal_token() -> None:
    response = client().post("/predict", files={"image": ("banana.jpg", jpeg_bytes(), "image/jpeg")})

    assert response.status_code == 401
    assert response.json()["error"]["code"] == "invalid_internal_token"


def test_predict_rejects_corrupt_image() -> None:
    response = client().post(
        "/predict",
        headers={"X-Internal-Token": "secret"},
        files={"image": ("banana.jpg", b"not an image", "image/jpeg")},
    )

    assert response.status_code == 422
    assert response.json()["error"]["code"] == "invalid_image"


def test_predict_rejects_invalid_confidence() -> None:
    response = client().post(
        "/predict",
        headers={"X-Internal-Token": "secret"},
        data={"confidence": "1.1"},
        files={"image": ("banana.jpg", jpeg_bytes(), "image/jpeg")},
    )

    assert response.status_code == 422


def test_predict_returns_original_coordinates_and_deterministic_summary() -> None:
    response = client().post(
        "/predict",
        headers={"X-Internal-Token": "secret"},
        data={"confidence": "0.45", "request_id": "req-1"},
        files={"image": ("banana.jpg", jpeg_bytes(), "image/jpeg")},
    )

    assert response.status_code == 200
    payload = response.json()
    assert payload["request_id"] == "req-1"
    assert payload["image"] == {"width": 32, "height": 48}
    assert payload["summary"] == {
        "dominant_class": "ripe",
        "dominant_confidence": 0.7,
        "total_objects": 3,
        "counts": {"ripe": 2, "rotten": 1},
    }
    assert payload["objects"][0]["bbox"] == {"x1": 1.0, "y1": 2.0, "x2": 20.0, "y2": 30.0}


def test_no_detections_returns_unknown() -> None:
    service = FakeModelService()
    service.predict = lambda image, confidence: Prediction([], 3.0, None)

    response = client(service).post(
        "/predict",
        headers={"X-Internal-Token": "secret"},
        files={"image": ("banana.jpg", jpeg_bytes(), "image/jpeg")},
    )

    assert response.status_code == 200
    assert response.json()["summary"] == {
        "dominant_class": "unknown",
        "dominant_confidence": None,
        "total_objects": 0,
        "counts": {},
    }


def test_unready_health_returns_503() -> None:
    service = FakeModelService()
    service.loaded = False
    service.error = "checkpoint could not be loaded"

    response = client(service).get("/health")

    assert response.status_code == 503
    assert response.json()["status"] == "unavailable"
