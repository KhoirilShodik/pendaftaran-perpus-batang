import { NextRequest, NextResponse } from 'next/server';

const MAX_FILE_SIZE = 2 * 1024 * 1024;
const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png'];
const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

export async function POST(req: NextRequest) {
  try {
    const formData = await req.formData();
    const file = formData.get('file') as File;
    const type = formData.get('type') as string;
    const ticketNo = formData.get('ticket_no') as string;

    if (!file || !type || !ticketNo) {
      return NextResponse.json({ error: 'Data tidak lengkap' }, { status: 400 });
    }

    const ext = file.name.split('.').pop()?.toLowerCase() || '';
    const isValidType = file.type
      ? ALLOWED_IMAGE_TYPES.includes(file.type)
      : ALLOWED_IMAGE_EXTENSIONS.includes(ext);

    if (!isValidType || !ALLOWED_IMAGE_EXTENSIONS.includes(ext)) {
      return NextResponse.json(
        { error: 'Format file harus JPG atau PNG.' },
        { status: 400 }
      );
    }

    if (file.size > MAX_FILE_SIZE) {
      const sizeMB = (file.size / (1024 * 1024)).toFixed(2).replace('.', ',');
      return NextResponse.json(
        { error: `Ukuran file terlalu besar (${sizeMB} MB). Maksimal 2 MB.` },
        { status: 400 }
      );
    }

    const fileName = `${type}_${ticketNo}_${Date.now()}.${ext}`;
    const folder = type === 'pas_foto' ? 'pas_foto' : 'foto_ktp';

    const phpFormData = new FormData();
    phpFormData.append('file', file);
    phpFormData.append('type', folder);
    phpFormData.append('filename', fileName);

    // Kirim ke Hostinger
    const phpResponse = await fetch('https://api.pendaftaran-perpus-batang.my.id/upload.php', {
      method: 'POST',
      headers: {
        'Authorization': 'Bearer dispuspa-batang-upload-secret-key-2026'
      },
      body: phpFormData
    });

    const data = await phpResponse.json();

    if (!phpResponse.ok) {
      return NextResponse.json({ error: data.error || 'Gagal upload' }, { status: phpResponse.status });
    }

    return NextResponse.json({ success: true, url: data.url, fileName });

  } catch (err: any) {
    return NextResponse.json({ error: err.message }, { status: 500 });
  }
}