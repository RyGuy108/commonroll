import type { PropsWithChildren, ReactNode } from 'react';
import {
  Linking,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import {
  BottomTabInset,
  Brand,
  Fonts,
  MaxContentWidth,
  Radius,
  Spacing,
} from '@/constants/theme';

type ScreenProps = PropsWithChildren<{
  refreshing?: boolean;
  onRefresh?: () => void;
}>;

export function Screen({ children, refreshing = false, onRefresh }: ScreenProps) {
  return (
    <SafeAreaView style={styles.safeArea} edges={['top', 'left', 'right']}>
      <ScrollView
        style={styles.scrollView}
        contentContainerStyle={styles.scrollContent}
        refreshControl={
          onRefresh ? (
            <RefreshControl
              refreshing={refreshing}
              onRefresh={onRefresh}
              tintColor={Brand.maroon}
              colors={[Brand.maroon]}
            />
          ) : undefined
        }>
        <View style={styles.page}>{children}</View>
      </ScrollView>
    </SafeAreaView>
  );
}

export function BrandHeader({
  eyebrow,
  title,
  description,
}: {
  eyebrow: string;
  title: string;
  description: string;
}) {
  return (
    <View style={styles.hero}>
      <View style={styles.brandRow}>
        <View style={styles.omBadge}>
          <Text accessibilityLabel="Om" style={styles.omText}>
            ॐ
          </Text>
        </View>
        <View style={styles.brandCopy}>
          <Text style={styles.brandName}>ISKCON OF ROUND ROCK</Text>
          <Text style={styles.eyebrow}>{eyebrow}</Text>
        </View>
      </View>
      <Text style={styles.heroTitle}>{title}</Text>
      <Text style={styles.heroDescription}>{description}</Text>
    </View>
  );
}

export function SectionHeading({
  eyebrow,
  title,
  action,
}: {
  eyebrow?: string;
  title: string;
  action?: ReactNode;
}) {
  return (
    <View style={styles.sectionHeading}>
      <View style={styles.sectionTitleWrap}>
        {eyebrow ? <Text style={styles.sectionEyebrow}>{eyebrow}</Text> : null}
        <Text style={styles.sectionTitle}>{title}</Text>
      </View>
      {action}
    </View>
  );
}

export function SurfaceCard({ children, accent = false }: PropsWithChildren<{ accent?: boolean }>) {
  return <View style={[styles.card, accent && styles.cardAccent]}>{children}</View>;
}

export function StatusBanner({
  kind,
  children,
}: PropsWithChildren<{ kind: 'preview' | 'live' | 'notice' }>) {
  return (
    <View
      accessibilityRole="alert"
      style={[
        styles.banner,
        kind === 'preview' && styles.previewBanner,
        kind === 'live' && styles.liveBanner,
      ]}>
      <View
        style={[
          styles.bannerDot,
          kind === 'preview' && styles.previewDot,
          kind === 'live' && styles.liveDot,
        ]}
      />
      <Text style={styles.bannerText}>{children}</Text>
    </View>
  );
}

export function Tag({ children }: PropsWithChildren) {
  return (
    <View style={styles.tag}>
      <Text style={styles.tagText}>{children}</Text>
    </View>
  );
}

type ActionButtonProps = {
  label: string;
  href?: string;
  onPress?: () => void;
  variant?: 'primary' | 'secondary' | 'quiet';
  disabled?: boolean;
};

export function ActionButton({
  label,
  href,
  onPress,
  variant = 'primary',
  disabled = false,
}: ActionButtonProps) {
  const handlePress = () => {
    if (disabled) {
      return;
    }
    if (onPress) {
      onPress();
      return;
    }
    if (href) {
      void Linking.openURL(href);
    }
  };

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      disabled={disabled}
      onPress={handlePress}
      style={({ pressed }) => [
        styles.button,
        variant === 'primary' && styles.primaryButton,
        variant === 'secondary' && styles.secondaryButton,
        variant === 'quiet' && styles.quietButton,
        disabled && styles.disabledButton,
        pressed && !disabled && styles.pressed,
      ]}>
      <Text
        style={[
          styles.buttonText,
          variant === 'primary' ? styles.primaryButtonText : styles.secondaryButtonText,
        ]}>
        {label}
      </Text>
    </Pressable>
  );
}

export function MetaLine({ symbol, children }: PropsWithChildren<{ symbol: string }>) {
  return (
    <View style={styles.metaLine}>
      <Text style={styles.metaSymbol}>{symbol}</Text>
      <Text style={styles.metaText}>{children}</Text>
    </View>
  );
}

export function EmptyState({ title, message }: { title: string; message: string }) {
  return (
    <SurfaceCard>
      <Text style={styles.emptySpark}>✦</Text>
      <Text style={styles.emptyTitle}>{title}</Text>
      <Text style={styles.emptyMessage}>{message}</Text>
    </SurfaceCard>
  );
}

export const memberStyles = StyleSheet.create({
  stack: { gap: Spacing.four },
  cardTitle: {
    color: Brand.maroon,
    fontFamily: Fonts.serif,
    fontSize: 24,
    fontWeight: '700',
    lineHeight: 30,
  },
  cardText: {
    color: Brand.muted,
    fontFamily: Fonts.sans,
    fontSize: 15,
    lineHeight: 23,
  },
  buttonRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.three,
    marginTop: Spacing.two,
  },
  tagRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.two,
  },
});

const styles = StyleSheet.create({
  safeArea: { flex: 1, backgroundColor: Brand.cream },
  scrollView: { flex: 1 },
  scrollContent: {
    alignItems: 'center',
    paddingBottom: BottomTabInset + Spacing.seven,
  },
  page: {
    width: '100%',
    maxWidth: MaxContentWidth,
    paddingHorizontal: Spacing.four,
    gap: Spacing.seven,
  },
  hero: {
    backgroundColor: Brand.maroon,
    borderBottomLeftRadius: Radius.large,
    borderBottomRightRadius: Radius.large,
    marginHorizontal: -Spacing.four,
    paddingHorizontal: Spacing.five,
    paddingTop: Spacing.six,
    paddingBottom: Spacing.seven,
    gap: Spacing.four,
  },
  brandRow: { flexDirection: 'row', alignItems: 'center', gap: Spacing.three },
  omBadge: {
    width: 48,
    height: 48,
    borderRadius: Radius.pill,
    borderWidth: 1,
    borderColor: '#BD8490',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#6D2936',
  },
  omText: { color: '#FFE28B', fontSize: 26, lineHeight: 34 },
  brandCopy: { flex: 1, gap: 1 },
  brandName: {
    color: Brand.white,
    fontFamily: Fonts.sans,
    fontSize: 14,
    fontWeight: '800',
    letterSpacing: 0.6,
  },
  eyebrow: {
    color: '#FFE28B',
    fontFamily: Fonts.sans,
    fontSize: 11,
    fontWeight: '800',
    letterSpacing: 1.6,
  },
  heroTitle: {
    color: Brand.white,
    fontFamily: Fonts.serif,
    fontSize: 38,
    fontWeight: '700',
    lineHeight: 43,
  },
  heroDescription: {
    color: '#F1DEE2',
    fontFamily: Fonts.sans,
    fontSize: 16,
    lineHeight: 24,
    maxWidth: 610,
  },
  sectionHeading: {
    flexDirection: 'row',
    alignItems: 'flex-end',
    justifyContent: 'space-between',
    gap: Spacing.four,
  },
  sectionTitleWrap: { flex: 1, gap: Spacing.one },
  sectionEyebrow: {
    color: '#A56300',
    fontFamily: Fonts.sans,
    fontSize: 11,
    fontWeight: '800',
    letterSpacing: 1.6,
    textTransform: 'uppercase',
  },
  sectionTitle: {
    color: Brand.maroon,
    fontFamily: Fonts.serif,
    fontSize: 30,
    fontWeight: '700',
    lineHeight: 36,
  },
  card: {
    backgroundColor: Brand.paper,
    borderRadius: Radius.medium,
    borderWidth: 1,
    borderColor: Brand.line,
    padding: Spacing.five,
    gap: Spacing.three,
    shadowColor: Brand.maroonDeep,
    shadowOffset: { width: 0, height: 7 },
    shadowOpacity: 0.06,
    shadowRadius: 18,
    elevation: 2,
  },
  cardAccent: { borderTopWidth: 4, borderTopColor: Brand.saffron },
  banner: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.three,
    paddingHorizontal: Spacing.four,
    paddingVertical: Spacing.three,
    borderRadius: Radius.small,
    backgroundColor: '#F3EEE6',
    borderWidth: 1,
    borderColor: Brand.line,
  },
  previewBanner: { backgroundColor: '#FFF3D6', borderColor: '#E8C56F' },
  liveBanner: { backgroundColor: '#E8F3EC', borderColor: '#A7C9B7' },
  bannerDot: { width: 8, height: 8, borderRadius: Radius.pill, backgroundColor: Brand.muted },
  previewDot: { backgroundColor: Brand.warning },
  liveDot: { backgroundColor: Brand.success },
  bannerText: { flex: 1, color: Brand.ink, fontFamily: Fonts.sans, fontSize: 13, lineHeight: 19 },
  tag: {
    alignSelf: 'flex-start',
    backgroundColor: Brand.saffronSoft,
    paddingHorizontal: Spacing.three,
    paddingVertical: 6,
    borderRadius: Radius.pill,
  },
  tagText: {
    color: Brand.maroon,
    fontFamily: Fonts.sans,
    fontSize: 11,
    fontWeight: '800',
    letterSpacing: 0.5,
    textTransform: 'uppercase',
  },
  button: {
    minHeight: 46,
    borderRadius: Radius.pill,
    paddingHorizontal: Spacing.five,
    paddingVertical: Spacing.three,
    alignItems: 'center',
    justifyContent: 'center',
  },
  primaryButton: { backgroundColor: Brand.maroon },
  secondaryButton: { backgroundColor: Brand.saffronSoft, borderWidth: 1, borderColor: '#E6C36B' },
  quietButton: { backgroundColor: Brand.paper, borderWidth: 1, borderColor: Brand.line },
  disabledButton: { opacity: 0.45 },
  pressed: { opacity: 0.78, transform: [{ scale: 0.99 }] },
  buttonText: { fontFamily: Fonts.sans, fontSize: 14, fontWeight: '800' },
  primaryButtonText: { color: Brand.white },
  secondaryButtonText: { color: Brand.maroon },
  metaLine: { flexDirection: 'row', alignItems: 'flex-start', gap: Spacing.two },
  metaSymbol: { width: 18, color: '#A56300', fontSize: 14, textAlign: 'center' },
  metaText: { flex: 1, color: Brand.muted, fontFamily: Fonts.sans, fontSize: 14, lineHeight: 20 },
  emptySpark: { color: Brand.saffron, fontSize: 30, textAlign: 'center' },
  emptyTitle: {
    color: Brand.maroon,
    fontFamily: Fonts.serif,
    fontSize: 22,
    fontWeight: '700',
    textAlign: 'center',
  },
  emptyMessage: {
    color: Brand.muted,
    fontFamily: Fonts.sans,
    fontSize: 14,
    lineHeight: 21,
    textAlign: 'center',
  },
});
