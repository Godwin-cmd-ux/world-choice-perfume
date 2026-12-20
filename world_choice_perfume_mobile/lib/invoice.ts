/**
 * Invoice download for the mobile app.
 *
 * Fetches the PDF from the same Laravel endpoint the website uses
 * (GET /api/{role}/{sales|orders}/{id}/invoice) with the signed-in staff
 * session headers, saves it in the app's document folder and hands it to the
 * Android PDF viewer. Nothing is cached between downloads; every call asks the
 * server again, so the server's authorisation check always runs.
 */
import * as FileSystem from 'expo-file-system/legacy';
import * as IntentLauncher from 'expo-intent-launcher';
import { API_BASE } from './config';
import { staffSession } from './staffSession';

export type InvoiceRolePrefix = 'cashier' | 'seller' | 'ba' | 'sm' | 'care' | 'admin';
export type InvoiceKind = 'sales' | 'orders';

export async function downloadInvoice(
  rolePrefix: InvoiceRolePrefix,
  kind: InvoiceKind,
  id: number | string,
  monitorBranch?: number | string | null,
): Promise<void> {
  const directory = FileSystem.documentDirectory;
  if (!directory) {
    throw new Error('This device has no storage available for the download.');
  }

  const target = `${directory}invoice-${rolePrefix}-${kind}-${id}.pdf`;

  const headers: Record<string, string> = { Accept: 'application/pdf' };
  const access = staffSession.getAccessToken();
  if (access) headers['X-Staff-Access'] = access;
  const session = staffSession.getSessionToken();
  if (session) headers['X-Staff-Session'] = session;

  let url = `${API_BASE}/${rolePrefix}/${kind}/${id}/invoice`;
  if (rolePrefix === 'cashier' && monitorBranch) {
    url += `?monitor_branch=${encodeURIComponent(String(monitorBranch))}`;
  }

  await FileSystem.deleteAsync(target, { idempotent: true }).catch(() => undefined);

  const download = FileSystem.createDownloadResumable(url, target, { headers });
  const result = await download.downloadAsync();

  if (!result || result.status !== 200) {
    await FileSystem.deleteAsync(target, { idempotent: true }).catch(() => undefined);
    throw new Error(
      result?.status === 403
        ? 'You are not allowed to download this invoice.'
        : 'The invoice could not be downloaded. Please try again.',
    );
  }

  const contentUri = await FileSystem.getContentUriAsync(result.uri);
  await IntentLauncher.startActivityAsync('android.intent.action.VIEW', {
    data: contentUri,
    type: 'application/pdf',
    flags: 1,
  });
}
