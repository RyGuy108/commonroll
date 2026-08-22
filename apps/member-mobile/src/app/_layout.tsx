import { DefaultTheme, Tabs, ThemeProvider } from 'expo-router';
import { StyleSheet, Text, type ColorValue } from 'react-native';
import { StatusBar } from 'expo-status-bar';

import { Brand, Fonts } from '@/constants/theme';
import { MemberAuthProvider } from '@/features/member/member-auth';
import { MemberDataProvider } from '@/features/member/member-data';

const memberTheme = {
  ...DefaultTheme,
  colors: {
    ...DefaultTheme.colors,
    primary: Brand.maroon,
    background: Brand.cream,
    card: Brand.paper,
    text: Brand.ink,
    border: Brand.line,
    notification: Brand.saffron,
  },
};

function TabIcon({ symbol, color }: { symbol: string; color: ColorValue }) {
  return <Text style={[styles.tabIcon, { color }]}>{symbol}</Text>;
}

export default function RootLayout() {
  return (
    <ThemeProvider value={memberTheme}>
      <MemberAuthProvider>
        <MemberDataProvider>
          <StatusBar style="light" />
          <Tabs
            screenOptions={{
              headerShown: false,
              tabBarActiveTintColor: Brand.maroon,
              tabBarInactiveTintColor: Brand.muted,
              tabBarStyle: styles.tabBar,
              tabBarLabelStyle: styles.tabLabel,
              tabBarHideOnKeyboard: true,
            }}>
            <Tabs.Screen
              name="index"
              options={{
                title: 'Home',
                tabBarIcon: ({ color }) => <TabIcon symbol="⌂" color={color} />,
              }}
            />
            <Tabs.Screen
              name="programs"
              options={{
                title: 'Programs',
                tabBarIcon: ({ color }) => <TabIcon symbol="▦" color={color} />,
              }}
            />
            <Tabs.Screen
              name="seva"
              options={{
                title: 'Seva',
                tabBarIcon: ({ color }) => <TabIcon symbol="♡" color={color} />,
              }}
            />
            <Tabs.Screen
              name="learning"
              options={{
                title: 'Vidya',
                tabBarIcon: ({ color }) => <TabIcon symbol="◇" color={color} />,
              }}
            />
            <Tabs.Screen
              name="account"
              options={{
                title: 'My Temple',
                tabBarIcon: ({ color }) => <TabIcon symbol="○" color={color} />,
              }}
            />
            <Tabs.Screen name="household" options={{ href: null }} />
            <Tabs.Screen name="activity" options={{ href: null }} />
            <Tabs.Screen name="preferences" options={{ href: null }} />
            <Tabs.Screen name="support" options={{ href: null }} />
          </Tabs>
        </MemberDataProvider>
      </MemberAuthProvider>
    </ThemeProvider>
  );
}

const styles = StyleSheet.create({
  tabBar: {
    backgroundColor: Brand.paper,
    borderTopColor: Brand.line,
    height: 72,
    paddingTop: 8,
    paddingBottom: 8,
  },
  tabLabel: {
    fontFamily: Fonts.sans,
    fontSize: 11,
    fontWeight: '700',
  },
  tabIcon: {
    fontFamily: Fonts.sans,
    fontSize: 22,
    fontWeight: '700',
    lineHeight: 25,
  },
});
