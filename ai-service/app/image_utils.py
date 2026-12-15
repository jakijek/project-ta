from io import BytesIO

from PIL import Image, ImageOps, UnidentifiedImageError


ALLOWED_FORMATS = {"JPEG", "PNG", "WEBP"}


class InvalidImage(ValueError):
    pass


def decode_image(content: bytes, max_bytes: int, max_pixels: int) -> Image.Image:
    if not content or len(content) > max_bytes:
        raise InvalidImage("Image is empty or exceeds the upload limit.")

    try:
        with Image.open(BytesIO(content)) as candidate:
            if candidate.format not in ALLOWED_FORMATS:
                raise InvalidImage("Only JPEG, PNG, and WEBP images are accepted.")
            if candidate.width * candidate.height > max_pixels:
                raise InvalidImage("Decoded image dimensions exceed the safety limit.")
            candidate.verify()
        with Image.open(BytesIO(content)) as candidate:
            return ImageOps.exif_transpose(candidate).convert("RGB")
    except (Image.DecompressionBombError, UnidentifiedImageError, OSError, ValueError) as exc:
        if isinstance(exc, InvalidImage):
            raise
        raise InvalidImage("The uploaded file is not a valid image.") from exc
