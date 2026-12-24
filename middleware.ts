import { NextResponse, type NextRequest } from 'next/server'
import { jwtVerify } from 'jose'

export async function middleware(request: NextRequest) {
  const token = request.cookies.get('admin_token')?.value;

  // Protect deeper /admin routes (if any)
  if (request.nextUrl.pathname.startsWith('/admin') && request.nextUrl.pathname !== '/admin') {
    if (!token) {
      return NextResponse.redirect(new URL('/admin', request.url));
    }
    try {
      const secret = new TextEncoder().encode(process.env.JWT_SECRET);
      await jwtVerify(token, secret);
    } catch (err) {
      const response = NextResponse.redirect(new URL('/admin', request.url));
      response.cookies.delete('admin_token');
      return response;
    }
  }

  // Protect admin API endpoints
  const isRegistrationsPath = request.nextUrl.pathname === '/api/registrations';
  const hasTicketNo = Boolean(request.nextUrl.searchParams.get('ticket_no')?.trim());
  const isProtectedRegistrationsRequest =
    isRegistrationsPath &&
    (request.method === 'PATCH' || (request.method === 'GET' && !hasTicketNo));

  const isAdminApi =
    request.nextUrl.pathname.startsWith('/api/admin') ||
    isProtectedRegistrationsRequest;

  if (isAdminApi) {
    if (!token) {
      return NextResponse.json({ error: 'Unauthorized' }, { status: 401 });
    }
    const jwtSecret = process.env.JWT_SECRET;
    if (!jwtSecret) {
      return NextResponse.json({ error: 'Server auth misconfigured' }, { status: 500 });
    }
    try {
      const secret = new TextEncoder().encode(jwtSecret);
      await jwtVerify(token, secret);
    } catch (err) {
      return NextResponse.json({ error: 'Invalid Token' }, { status: 401 });
    }
  }

  return NextResponse.next();
}

export const config = {
  matcher: [
    '/((?!_next/static|_next/image|favicon.ico|.*\\.(?:svg|png|jpg|jpeg|gif|webp)$).*)',
  ],
}
