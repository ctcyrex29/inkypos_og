import { File, Paths } from 'expo-file-system';
import * as Sharing from 'expo-sharing';
import { useEffect, useRef, useState, type ComponentType, type Ref } from 'react';
import { ActivityIndicator, BackHandler, Linking, StyleSheet, Text, View } from 'react-native';
import { WebView as RNWebView, type WebViewMessageEvent } from 'react-native-webview';
import type { AndroidWebViewProps, IOSWebViewProps } from 'react-native-webview/lib/WebViewTypes';
import { ScannerModal } from '@/features/checkout/ScannerModal';
import { Banner, Button } from '@/ui/components';
import { fontSize, spacing, useColors } from '@/ui/theme';
import { answerScript, parseBridgeMessage, sameOrigin } from './bridge';

/** The parts of the web view's handle this screen uses. */
interface WebHandle {
  goBack: () => void;
  reload: () => void;
  injectJavaScript: (script: string) => void;
}

// The package types every platform's props at once, which this React version reduces to never; Android and iOS are what the till runs on.
const WebView = RNWebView as unknown as ComponentType<Omit<AndroidWebViewProps, 'ref'> & Pick<IOSWebViewProps, 'allowsBackForwardNavigationGestures' | 'onContentProcessDidTerminate' | 'sharedCookiesEnabled'> & { ref?: Ref<WebHandle> }>;

interface Props {
  /** e.g. https://inkyposog.vercel.app */
  origin: string;
  /** The page to open first, e.g. /app or /app/products?barcode=600… */
  path: string;
}

/**
 * The whole web back office (products, stock, reports, staff, settings…) on the
 * till, for managers. It is the same site as in a browser, so it is always up
 * to date; the till's own data, sync and offline selling carry on underneath.
 * The page asks the app to scan barcodes with the camera and to share exports.
 */
export function BackOfficeScreen({ origin, path }: Props) {
  const colors = useColors();
  const web = useRef<WebHandle>(null);
  const canGoBack = useRef(false);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);
  const [scanFor, setScanFor] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  // Android's back button steps back through the back office before leaving it.
  useEffect(() => {
    const sub = BackHandler.addEventListener('hardwareBackPress', () => {
      if (!canGoBack.current) return false;
      web.current?.goBack();
      return true;
    });
    return () => sub.remove();
  }, []);

  const answer = (detail: { id: string; code?: string | null; ok?: boolean }) => web.current?.injectJavaScript(answerScript(detail));

  const onMessage = (event: WebViewMessageEvent) => {
    // Only the back office itself may use the camera or hand over files.
    if (!sameOrigin(event.nativeEvent.url, origin)) return;
    const request = parseBridgeMessage(event.nativeEvent.data);
    if (!request) return;
    if (request.type === 'scan') {
      setScanFor(request.id);
      return;
    }
    void (async () => {
      try {
        const file = new File(Paths.cache, request.filename);
        if (file.exists) file.delete();
        file.write(request.base64, { encoding: 'base64' });
        if (await Sharing.isAvailableAsync()) await Sharing.shareAsync(file.uri, { mimeType: request.mimeType, dialogTitle: request.filename });
        else setNotice(`Saved ${request.filename}, but this phone cannot share files.`);
        answer({ id: request.id, ok: true });
      } catch (e) {
        setNotice(`Could not save ${request.filename}: ${(e as Error).message}`);
        answer({ id: request.id, ok: false });
      }
    })();
  };

  if (failed) {
    return (
      <View style={styles.centre}>
        <Banner tone="warning" title="The back office needs the internet" body="Selling, receipts and sync keep working on the till. Try again when the phone is online." />
        <Button
          label="Try again"
          icon="refresh"
          onPress={() => {
            setFailed(false);
            setLoading(true);
          }}
        />
      </View>
    );
  }

  return (
    <View style={{ flex: 1, backgroundColor: colors.background }}>
      {notice ? (
        <View style={{ padding: spacing.sm }}>
          <Banner tone="warning" title={notice} />
        </View>
      ) : null}
      <WebView
        ref={web}
        source={{ uri: `${origin}${path}` }}
        style={{ flex: 1, backgroundColor: colors.background }}
        domStorageEnabled
        sharedCookiesEnabled
        setSupportMultipleWindows={false}
        allowsBackForwardNavigationGestures
        onMessage={onMessage}
        onLoadEnd={() => setLoading(false)}
        onError={() => setFailed(true)}
        onNavigationStateChange={(state) => {
          canGoBack.current = state.canGoBack;
        }}
        onShouldStartLoadWithRequest={(request) => {
          if (sameOrigin(request.url, origin)) return true;
          // Links elsewhere (WhatsApp, email, other sites) open outside the app.
          void Linking.openURL(request.url).catch(() => undefined);
          return false;
        }}
        // The page restarts if Android reclaims its memory; reload instead of showing a blank screen.
        onRenderProcessGone={() => web.current?.reload()}
        onContentProcessDidTerminate={() => web.current?.reload()}
      />
      {loading ? (
        <View style={[StyleSheet.absoluteFill, styles.centre, { backgroundColor: colors.background }]} pointerEvents="none">
          <ActivityIndicator size="large" color={colors.primary} />
          <Text style={{ color: colors.textMuted, fontSize: fontSize.sm, textAlign: 'center' }}>
            Opening the back office… The first visit after a quiet spell can take up to a minute.
          </Text>
        </View>
      ) : null}
      {scanFor ? (
        <ScannerModal
          onClose={() => {
            answer({ id: scanFor, code: null });
            setScanFor(null);
          }}
          onScanned={(code) => {
            answer({ id: scanFor, code });
            setScanFor(null);
          }}
        />
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  centre: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: spacing.lg, padding: spacing.xl },
});
