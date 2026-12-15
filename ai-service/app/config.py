from functools import lru_cache
from pathlib import Path

from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict


SERVICE_ROOT = Path(__file__).resolve().parents[1]


class Settings(BaseSettings):
    model_config = SettingsConfigDict(env_file=SERVICE_ROOT / ".env", extra="ignore")

    model_path: Path = SERVICE_ROOT / "models" / "weights.pt"
    inference_device: str = "cpu"
    inference_confidence: float = Field(default=0.45, gt=0, le=1)
    max_upload_mb: int = Field(default=10, gt=0, le=100)
    max_image_pixels: int = Field(default=25_000_000, gt=0)
    internal_api_token: str = ""
    host: str = "127.0.0.1"
    port: int = 8100


@lru_cache
def get_settings() -> Settings:
    return Settings()
