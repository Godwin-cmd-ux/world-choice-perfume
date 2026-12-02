import { Ionicons } from '@expo/vector-icons';
import { useEffect } from 'react';
import { ActivityIndicator, AppState, Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { BUTTON, COLORS, GOLD_SHADOW, RADIUS } from '../../lib/theme';
import {
  applyOtaUpdate,
  dismissOptionalUpdate,
  downloadAndInstallApk,
  ensureUpdateCheck,
  openInstallPermissionSettings,
  useUpdateState,
} from '../../lib/update/store';

/**
 * The update modal — the only place an OTA or installation prompt is shown.
 *
 * Mounted by the four authorized screens (see lib/update/routes.ts). It renders
 * whatever the shared controller says, so leaving one authorized screen and
 * arriving at another never produces a second modal or a second request.
 *
 * Mandatory updates have no Later button and the Android back button cannot
 * close the modal; the app-level redirect in app/_layout.tsx makes sure a
 * mandatory update found on any other route sends the user here rather than
 * leaving them on a screen that shows nothing.
 */
const OTA_TITLE = 'New Updates Available!';
const OTA_MESSAGE =
  "Some functionality may fail if you don't update your application. We recommend installing the latest version to enjoy the latest improvements and avoid possible problems.";

const APK_TITLE = 'Install New Application Please!';
const APK_MESSAGE =
  "Some functionality may fail if you don't reinstall the application. Please download and install the latest application to ensure all features work correctly.";

export function UpdateGate() {
  const state = useUpdateState();

  // A silent check each time one of the four screens presents itself. The
  // controller de-duplicates, so navigating between them is cheap.
  useEffect(() => {
    void ensureUpdateCheck();
  }, []);

  // Coming back from the Android installer: if the install completed, the
  // native version has moved on and the check clears the prompt by itself.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', (next) => {
      if (next === 'active') void ensureUpdateCheck(true);
    });

    return () => subscription.remove();
  }, []);

  const { release, status, mandatory } = state;

  const visible =
    release !== null &&
    status !== 'idle' &&
    status !== 'checking' &&
    (mandatory || !state.dismissed);

  if (!visible || !release) return null;

  const isOta = release.release_type === 'ota';
  const busy = status === 'applying' || status === 'downloading' || status === 'installing';
  const failed = status === 'error';
  const percent = state.progress === null ? null : Math.round(Math.min(1, Math.max(0, state.progress)) * 100);

  const primaryLabel = isOta ? 'Update Now' : 'Download Now';
  const start = () => {
    if (isOta) void applyOtaUpdate();
    else void downloadAndInstallApk();
  };

  return (
    <Modal
      visible
      transparent
      animationType="fade"
      statusBarTranslucent
      // Mandatory updates cannot be closed with the Android back button.
      onRequestClose={mandatory ? () => undefined : dismissOptionalUpdate}
    >
      <View style={styles.backdrop}>
        <Pressable
          style={StyleSheet.absoluteFill}
          onPress={mandatory ? undefined : dismissOptionalUpdate}
          accessibilityLabel="Close update prompt"
        />

        <View style={styles.card}>
          <View style={styles.iconCircle}>
            <Ionicons
              name={isOta ? 'cloud-download-outline' : 'phone-portrait-outline'}
              size={26}
              color={COLORS.gold}
            />
          </View>

          <Text style={styles.eyebrow}>World Choice Perfume</Text>
          <Text style={styles.title}>{isOta ? OTA_TITLE : APK_TITLE}</Text>
          <Text style={styles.message}>{isOta ? OTA_MESSAGE : APK_MESSAGE}</Text>

          <View style={styles.metaRow}>
            <Text style={styles.meta}>Version {release.version}</Text>
            {release.build_number ? (
              <>
                <Text style={styles.metaDot}>•</Text>
                <Text style={styles.meta}>Build {release.build_number}</Text>
              </>
            ) : null}
            <View style={styles.badge}>
              <Text style={styles.badgeText}>{isOta ? 'In-app update' : 'New APK'}</Text>
            </View>
          </View>

          {mandatory ? (
            <View style={styles.mandatoryNote}>
              <Ionicons name="lock-closed-outline" size={14} color={COLORS.gold} />
              <Text style={styles.mandatoryText}>This update is required to keep using the app.</Text>
            </View>
          ) : null}

          {release.release_notes ? (
            <ScrollView style={styles.notes} contentContainerStyle={styles.notesContent}>
              <Text style={styles.notesText}>{release.release_notes}</Text>
            </ScrollView>
          ) : null}

          {busy || failed ? (
            <View style={styles.statusBox}>
              {busy && percent !== null ? (
                <>
                  <View style={styles.progressTrack}>
                    <View style={[styles.progressFill, { width: `${percent}%` }]} />
                  </View>
                  <Text style={styles.statusText}>
                    {state.message ?? 'Working…'} {percent}%
                  </Text>
                </>
              ) : (
                <View style={styles.statusRow}>
                  {busy ? <ActivityIndicator size="small" color={COLORS.gold} /> : null}
                  <Text style={[styles.statusText, failed && styles.statusError]}>
                    {state.message ?? (failed ? 'Something went wrong. Please try again.' : 'Working…')}
                  </Text>
                </View>
              )}
            </View>
          ) : null}

          <Pressable
            onPress={start}
            disabled={busy}
            style={({ pressed }) => [styles.primaryButton, GOLD_SHADOW, pressed && styles.pressed, busy && styles.disabled]}
            accessibilityRole="button"
          >
            {busy ? (
              <ActivityIndicator size="small" color={BUTTON.text} />
            ) : (
              <>
                <Ionicons name={isOta ? 'download-outline' : 'cloud-download-outline'} size={18} color={BUTTON.text} />
                <Text style={styles.primaryText}>{failed ? 'Try Again' : primaryLabel}</Text>
              </>
            )}
          </Pressable>

          {!isOta && (failed || status === 'installing') ? (
            <Pressable
              onPress={() => void openInstallPermissionSettings()}
              style={({ pressed }) => [styles.linkButton, pressed && styles.pressed]}
              accessibilityRole="button"
            >
              <Ionicons name="settings-outline" size={15} color={COLORS.gold} />
              <Text style={styles.linkText}>Open install settings</Text>
            </Pressable>
          ) : null}

          {!mandatory ? (
            <Pressable
              onPress={dismissOptionalUpdate}
              disabled={busy}
              style={({ pressed }) => [styles.laterButton, pressed && styles.pressed, busy && styles.disabled]}
              accessibilityRole="button"
            >
              <Text style={styles.laterText}>Later</Text>
            </Pressable>
          ) : null}
        </View>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: 'rgba(4, 8, 10, 0.72)',
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: 22,
  },
  card: {
    width: '100%',
    maxWidth: 420,
    backgroundColor: COLORS.bgRaised,
    borderRadius: RADIUS.lg,
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
    paddingHorizontal: 20,
    paddingTop: 22,
    paddingBottom: 18,
    gap: 10,
  },
  iconCircle: {
    width: 52,
    height: 52,
    borderRadius: 26,
    alignSelf: 'center',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
    marginBottom: 2,
  },
  eyebrow: {
    color: COLORS.goldDark,
    fontSize: 10.5,
    fontWeight: '700',
    letterSpacing: 2.4,
    textTransform: 'uppercase',
    textAlign: 'center',
  },
  title: {
    color: COLORS.text,
    fontSize: 21,
    fontWeight: '800',
    textAlign: 'center',
  },
  message: {
    color: COLORS.textSecondary,
    fontSize: 13.5,
    lineHeight: 20,
    textAlign: 'center',
  },
  metaRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    flexWrap: 'wrap',
    gap: 6,
    marginTop: 2,
  },
  meta: {
    color: COLORS.textMuted,
    fontSize: 11.5,
    fontWeight: '600',
  },
  metaDot: {
    color: COLORS.textMuted,
    fontSize: 11.5,
  },
  badge: {
    borderRadius: RADIUS.pill,
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
    paddingHorizontal: 8,
    paddingVertical: 2,
  },
  badgeText: {
    color: COLORS.gold,
    fontSize: 10,
    fontWeight: '700',
    letterSpacing: 0.4,
  },
  mandatoryNote: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
    backgroundColor: COLORS.surface,
    borderRadius: RADIUS.md,
    borderWidth: 1,
    borderColor: COLORS.goldBorder,
    paddingHorizontal: 10,
    paddingVertical: 8,
  },
  mandatoryText: {
    color: COLORS.gold,
    fontSize: 11.5,
    fontWeight: '700',
    flexShrink: 1,
  },
  notes: {
    maxHeight: 96,
    borderRadius: RADIUS.md,
    backgroundColor: COLORS.surface,
    borderWidth: 1,
    borderColor: COLORS.border,
  },
  notesContent: {
    padding: 10,
  },
  notesText: {
    color: COLORS.textSecondary,
    fontSize: 12.5,
    lineHeight: 18,
  },
  statusBox: {
    gap: 6,
  },
  statusRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
  },
  statusText: {
    color: COLORS.textSecondary,
    fontSize: 12,
    lineHeight: 17,
    flexShrink: 1,
  },
  statusError: {
    color: COLORS.danger,
  },
  progressTrack: {
    height: 6,
    borderRadius: 3,
    backgroundColor: COLORS.border,
    overflow: 'hidden',
  },
  progressFill: {
    height: 6,
    borderRadius: 3,
    backgroundColor: COLORS.gold,
  },
  primaryButton: {
    minHeight: 50,
    borderRadius: RADIUS.md,
    backgroundColor: BUTTON.fill,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
    paddingHorizontal: 20,
    paddingVertical: 14,
    marginTop: 4,
  },
  primaryText: {
    color: BUTTON.text,
    fontSize: 15,
    fontWeight: '800',
    letterSpacing: 0.4,
  },
  laterButton: {
    minHeight: 44,
    borderRadius: RADIUS.md,
    borderWidth: 1,
    borderColor: COLORS.border,
    alignItems: 'center',
    justifyContent: 'center',
  },
  laterText: {
    color: COLORS.textSecondary,
    fontSize: 14,
    fontWeight: '700',
  },
  linkButton: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    paddingVertical: 6,
  },
  linkText: {
    color: COLORS.gold,
    fontSize: 12.5,
    fontWeight: '700',
  },
  pressed: { opacity: 0.82 },
  disabled: { opacity: 0.55 },
});
