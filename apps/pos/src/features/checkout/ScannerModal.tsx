import { CameraView, useCameraPermissions } from 'expo-camera';
import * as Haptics from 'expo-haptics';
import { useRef } from 'react';
import { Modal, StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/components';
import { fontSize, radius, spacing } from '@/ui/theme';

/** After reading a code, ignore the camera this long (it reports the same code many times a second). */
const PAUSE_MS = 900;
/** The same code again within this long is the same item still in view, not a second one. */
const SAME_CODE_MS = 2500;

/**
 * Full-screen camera that reads barcodes.
 *
 * Single (default): reports the first code it reads; the caller closes it.
 * Continuous: stays open so a cashier can scan item after item; `status`
 * shows what happened to the last one and Done closes it.
 */
export function ScannerModal({
  onScanned,
  onClose,
  continuous = false,
  status,
}: {
  onScanned: (code: string) => void;
  onClose: () => void;
  continuous?: boolean;
  /** e.g. "Added White bread" or "No product with barcode 600…" (continuous mode). */
  status?: { text: string; ok: boolean } | null;
}) {
  const [permission, requestPermission] = useCameraPermissions();
  const done = useRef(false);
  const last = useRef<{ code: string; at: number } | null>(null);

  const read = (code: string) => {
    if (!continuous) {
      if (done.current) return;
      done.current = true;
      onScanned(code);
      return;
    }
    const now = Date.now();
    const prev = last.current;
    if (prev && (now - prev.at < PAUSE_MS || (prev.code === code && now - prev.at < SAME_CODE_MS))) return;
    last.current = { code, at: now };
    void Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium).catch(() => undefined);
    onScanned(code);
  };

  return (
    <Modal animationType="slide" onRequestClose={onClose}>
      <View style={styles.screen}>
        {permission?.granted ? (
          <CameraView
            style={StyleSheet.absoluteFill}
            facing="back"
            barcodeScannerSettings={{ barcodeTypes: ['ean13', 'ean8', 'upc_a', 'upc_e', 'code128', 'code39', 'itf14', 'qr'] }}
            onBarcodeScanned={({ data }) => read(data)}
          />
        ) : (
          <View style={styles.centre}>
            <Text style={styles.text}>The camera is needed to scan barcodes.</Text>
            {permission?.canAskAgain !== false ? (
              <Button label="Allow camera" onPress={() => void requestPermission()} />
            ) : (
              <Text style={styles.text}>Camera access was refused. Enable it in the phone’s settings.</Text>
            )}
          </View>
        )}
        {permission?.granted ? (
          <View style={styles.guide} pointerEvents="none">
            <View style={styles.frame} />
            <Text style={styles.hint}>{continuous ? 'Scan each item. Hold the next one up when you feel the buzz.' : 'Point the camera at the barcode.'}</Text>
          </View>
        ) : null}
        <View style={styles.footer}>
          {continuous && status ? (
            <View accessibilityRole="alert" style={[styles.status, { backgroundColor: status.ok ? '#15803D' : '#B91C1C' }]}>
              <Text style={styles.statusText} numberOfLines={2}>
                {status.text}
              </Text>
            </View>
          ) : null}
          <Button label={continuous ? 'Done' : 'Cancel'} tone="secondary" onPress={onClose} />
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: '#000' },
  centre: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: spacing.lg, padding: spacing.xl },
  text: { color: '#fff', fontSize: fontSize.md, textAlign: 'center' },
  guide: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0, alignItems: 'center', justifyContent: 'center', gap: spacing.lg },
  frame: { width: '78%', height: 170, borderWidth: 3, borderColor: 'rgba(255,255,255,0.9)', borderRadius: radius.lg },
  hint: { color: '#fff', fontSize: fontSize.sm, textAlign: 'center', paddingHorizontal: spacing.xl, textShadowColor: '#000', textShadowRadius: 4 },
  footer: { position: 'absolute', left: spacing.xl, right: spacing.xl, bottom: spacing.xxl, gap: spacing.md },
  status: { borderRadius: radius.md, paddingVertical: spacing.md, paddingHorizontal: spacing.lg },
  statusText: { color: '#fff', fontSize: fontSize.md, fontWeight: '700', textAlign: 'center' },
});
