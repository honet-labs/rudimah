/**
 * Seragamkan gambar pilihan pengguna menjadi JPEG sebelum diunggah.
 * Kamera iPhone mengirim HEIC (sebagian tanpa ekstensi) yang ditolak validator server,
 * sehingga foto tampak terpilih tetapi lampiran tidak pernah tersimpan.
 */
export async function toJpegFile(
  file: File,
  { maxDimension = 2560, quality = 0.9 }: { maxDimension?: number; quality?: number } = {}
): Promise<File> {
  const image = await loadImage(file);

  const scale = Math.min(1, maxDimension / Math.max(image.naturalWidth, image.naturalHeight));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
  canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));

  const context = canvas.getContext('2d');
  if (!context) {
    throw new Error('Peramban ini tidak mendukung pengolahan gambar.');
  }

  // Latar putih agar PNG transparan tidak menjadi hitam saat dikonversi ke JPEG.
  context.fillStyle = '#FFFFFF';
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(image, 0, 0, canvas.width, canvas.height);

  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
  if (!blob) {
    throw new Error('Gambar gagal dikonversi ke JPEG.');
  }

  const baseName = file.name.replace(/\.[^./\\]+$/, '') || 'gambar';
  return new File([blob], `${baseName}.jpg`, { type: 'image/jpeg', lastModified: Date.now() });
}

function loadImage(file: File): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const objectUrl = URL.createObjectURL(file);
    const image = new Image();

    image.onload = () => {
      URL.revokeObjectURL(objectUrl);
      resolve(image);
    };
    image.onerror = () => {
      URL.revokeObjectURL(objectUrl);
      reject(new Error(`Berkas "${file.name}" tidak dapat dibaca sebagai gambar. Pilih JPG/PNG, atau ubah pengaturan kamera ke format paling kompatibel.`));
    };

    image.src = objectUrl;
  });
}
